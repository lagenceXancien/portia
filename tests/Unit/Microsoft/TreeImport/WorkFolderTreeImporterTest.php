<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use Microsoft\Application\TreeImport\SharePointFolder;
use Microsoft\Application\TreeImport\SharePointFolderTree;
use Microsoft\Application\TreeImport\TreeBindingPlanner;
use Microsoft\Application\TreeImport\TreeChoice;
use Microsoft\Application\TreeImport\TreeChoiceApplier;
use Microsoft\Application\TreeImport\TreeFolderResolver;
use Microsoft\Application\TreeImport\TreeImportContext;
use Microsoft\Application\TreeImport\TreeImportLine;
use Microsoft\Application\TreeImport\TreeImportMode;
use Microsoft\Application\TreeImport\TreeImportReport;
use Microsoft\Application\TreeImport\WorkFolderTreeImporter;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemorySharePointTreeGateway;
use Tests\Support\InMemoryWorkFolderRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain et SharePoint, lot 3 : l'aperçu n'écrit rien, la création lie
 * les dossiers parents d'abord, une seconde passe ne crée rien, une
 * liaison existante qui couvre un chemin bloque la ligne, une règle qui
 * met une équipe sous un client est refusée, une branche ignorée disparaît.
 */
final class WorkFolderTreeImporterTest extends TestCase
{
    private UserEntity $owner;

    private WorkspaceEntity $workspace;

    private InMemoryWorkFolderRepository $folders;

    private InMemorySharePointTreeGateway $gateway;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence'));
        $this->folders = new InMemoryWorkFolderRepository();
        $this->gateway = new InMemorySharePointTreeGateway($this->workspace);
    }

    public function testThePreviewDescribesEverythingAndWritesNothing(): void
    {
        $report = $this->runTree(TreeImportMode::DRY_RUN);

        self::assertCount(8, $report->lines());
        self::assertSame(['to create' => 8], $report->folderCounts());
        self::assertSame(['to bind' => 8], $report->bindingCounts());
        self::assertFalse($report->hasProblems());
        self::assertSame(0, $this->folders->count(), 'nothing is created');
        self::assertSame([], $this->gateway->bindings, 'nothing is bound');
        self::assertSame('Pôle Créa / Orange / Tabaski 2026', $report->lines()[2]->label);
        self::assertSame('team', $report->lines()[0]->type);
        self::assertSame('client', $report->lines()[1]->type);
        self::assertSame('project', $report->lines()[2]->type);
    }

    public function testTheRunCreatesAndBindsParentsFirstThenCreatesNothingMore(): void
    {
        $first = $this->runTree(TreeImportMode::APPLY);

        self::assertSame(['created' => 8], $first->folderCounts());
        self::assertSame(['bound' => 8], $first->bindingCounts());
        self::assertSame(8, $this->folders->count());
        self::assertCount(8, $this->gateway->bindings);
        $tabaski = $this->folder('Tabaski 2026');
        self::assertSame(WorkFolderType::PROJECT, $tabaski->getType());
        self::assertSame('Orange', $tabaski->getParent()?->getName());
        self::assertSame(WorkFolderType::TEAM, $this->folder('Pôle Créa')->getType());
        self::assertNull($this->folder('Pôle Créa')->getParent());
        self::assertSame(WorkFolderType::CLIENT, $this->folder('Orange')->getType());
        self::assertFalse($this->gateway->bindings[0]->includesSubfolders(), 'bindings never take the subfolders');
        self::assertSame('/Pôle Créa/Orange/Tabaski 2026', $this->gateway->bindings[2]->getDisplayPath());
        self::assertSame('item-tabaski', $this->gateway->bindings[2]->getFolderItemId());

        $second = $this->runTree(TreeImportMode::APPLY);

        self::assertSame(['exists' => 8], $second->folderCounts());
        self::assertSame(['already bound' => 8], $second->bindingCounts());
        self::assertSame(8, $this->folders->count(), 'the second run creates nothing');
        self::assertCount(8, $this->gateway->bindings, 'the second run binds nothing');
    }

    public function testAnExistingFolderIsFoundWithoutItsCaseAndNeverRenamed(): void
    {
        (new WorkFolderService($this->folders))->create($this->workspace, WorkFolderType::TEAM, 'PÔLE CRÉA', $this->owner);

        $report = $this->runTree(TreeImportMode::APPLY);

        self::assertSame(['exists' => 1, 'created' => 7], $report->folderCounts());
        self::assertSame('PÔLE CRÉA', $this->folder('PÔLE CRÉA')->getName(), 'the existing folder keeps its name');
        self::assertSame('PÔLE CRÉA', $this->folder('Orange')->getParent()?->getName());
    }

    public function testABindingThatAlreadyCoversThePathBlocksTheLine(): void
    {
        // The test folder « Veilles », bound to the root of the library with its subfolders.
        $veilles = (new WorkFolderService($this->folders))
            ->create($this->workspace, WorkFolderType::CLIENT, 'Veilles', $this->owner);
        $this->gateway->alreadyBound($veilles, '/', true);

        $preview = $this->runTree(TreeImportMode::DRY_RUN);

        self::assertTrue($preview->hasProblems());
        self::assertSame(['blocked' => 8], $preview->bindingCounts());
        self::assertStringContainsString('folder "Veilles" bound to / with its subfolders', $preview->lines()[0]->detail);

        $apply = $this->runTree(TreeImportMode::APPLY);

        self::assertSame(['created' => 8], $apply->folderCounts(), 'folders are still created');
        self::assertSame(['blocked' => 8], $apply->bindingCounts(), 'nothing is bound over an existing import');
        self::assertCount(1, $this->gateway->bindings);
    }

    public function testAFolderOfAnotherTypeIsReportedAndLeftAsItIs(): void
    {
        (new WorkFolderService($this->folders))->create($this->workspace, WorkFolderType::CLIENT, 'Pôle Créa', $this->owner);

        $report = $this->runTree(TreeImportMode::APPLY);

        self::assertTrue($report->hasProblems());
        self::assertSame(TreeImportLine::FOLDER_ERROR, $report->lines()[0]->folder);
        self::assertSame(TreeImportLine::BINDING_NONE, $report->lines()[0]->binding);
        self::assertStringContainsString('exists as a client, the rule wants a team', $report->lines()[0]->detail);
        // Nothing below a refused folder is touched: only the other team and its three folders are created.
        self::assertSame(['error' => 1, 'created' => 4], $report->folderCounts());
        self::assertSame(WorkFolderType::CLIENT, $this->folder('Pôle Créa')->getType(), 'never retyped');
    }

    public function testARuleThatPutsATeamBelowAClientIsRefusedOnTheLine(): void
    {
        $choice = new TreeChoice([WorkFolderType::CLIENT, WorkFolderType::TEAM]);

        $report = $this->runTree(TreeImportMode::DRY_RUN, $choice);

        self::assertTrue($report->hasProblems());
        self::assertSame(['to create' => 2, 'error' => 3], $report->folderCounts());
        self::assertSame('a team stays at the top of the workspace', $report->lines()[1]->detail);
        self::assertSame(0, $this->folders->count());
    }

    public function testAnIgnoredBranchAndAnExceptionFollowTheOwnersChoice(): void
    {
        $choice = new TreeChoice(
            [WorkFolderType::TEAM, WorkFolderType::CLIENT, WorkFolderType::PROJECT],
            ['item-archives' => TreeChoice::IGNORE, 'item-interne' => WorkFolderType::CLIENT],
        );

        $report = $this->runTree(TreeImportMode::APPLY, $choice);

        self::assertSame(['created' => 6], $report->folderCounts());
        self::assertNull($this->findFolder('Archives'), 'the ignored branch is not created');
        self::assertNull($this->findFolder('2019'), 'nor anything below it');
        self::assertSame(WorkFolderType::CLIENT, $this->folder('Interne')->getType(), 'the exception wins over the level rule');
    }

    private function runTree(TreeImportMode $mode, ?TreeChoice $choice = null): TreeImportReport
    {
        $choice ??= new TreeChoice([WorkFolderType::TEAM, WorkFolderType::CLIENT, WorkFolderType::PROJECT]);
        $tree = (new TreeChoiceApplier())->apply($this->library(), $choice);
        $context = new TreeImportContext($tree, $this->workspace, $this->owner, $this->gateway);

        return $this->importer()->run($context, $mode);
    }

    /** The library as SharePoint shows it: two teams, their clients, their projects; eight folders. */
    private function library(): SharePointFolderTree
    {
        return new SharePointFolderTree([
            new SharePointFolder('item-crea', 'Pôle Créa', '/Pôle Créa', [
                new SharePointFolder('item-orange', 'Orange', '/Pôle Créa/Orange', [
                    new SharePointFolder('item-tabaski', 'Tabaski 2026', '/Pôle Créa/Orange/Tabaski 2026'),
                    new SharePointFolder('item-identite', 'Identité visuelle', '/Pôle Créa/Orange/Identité visuelle'),
                ]),
            ]),
            new SharePointFolder('item-digital', 'Pôle Digital', '/Pôle Digital', [
                new SharePointFolder('item-interne', 'Interne', '/Pôle Digital/Interne'),
                new SharePointFolder('item-archives', 'Archives', '/Pôle Digital/Archives', [
                    new SharePointFolder('item-2019', '2019', '/Pôle Digital/Archives/2019'),
                ]),
            ]),
        ], 3, false);
    }

    private function importer(): WorkFolderTreeImporter
    {
        $gateway = $this->gateway;
        $bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $bindings->method('findForWorkspaceWorkFolder')->willReturnCallback(
            static function ($workspaceId, WorkFolderEntity $folder) use ($gateway): ?SharePointBindingEntity {
                foreach ($gateway->bindings as $binding) {
                    if ($binding->getWorkFolder() === $folder) {
                        return $binding;
                    }
                }

                return null;
            },
        );

        return new WorkFolderTreeImporter(
            new TreeFolderResolver($this->folders, new WorkFolderService($this->folders)),
            new TreeBindingPlanner($bindings),
        );
    }

    private function folder(string $name): WorkFolderEntity
    {
        return $this->findFolder($name) ?? self::fail('No folder named ' . $name);
    }

    private function findFolder(string $name): ?WorkFolderEntity
    {
        foreach ($this->folders as $folder) {
            if ($folder->getName() === $name) {
                return $folder;
            }
        }

        return null;
    }
}
