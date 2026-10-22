<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use Microsoft\Application\TreeImport\TreeBindingPlanner;
use Microsoft\Application\TreeImport\TreeDefinitionReader;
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
 * Import d'arborescence : l'essai à blanc n'écrit rien, l'import crée et
 * lie les dossiers parents d'abord, un second import ne crée rien, une
 * liaison existante qui couvre un chemin bloque la ligne, et --sync crée
 * les sources.
 */
final class WorkFolderTreeImporterTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/import/work-folder-tree.json';

    private const PATHS = [
        '/Clients/Orange',
        '/Clients/Orange/Tabaski 2026',
        '/Clients/Orange/Tabaski 2026/Tournage',
        '/Clients/Orange/Identite visuelle',
        '/Clients/Ecobank',
        '/Clients/Ecobank/40 ans',
    ];

    private UserEntity $owner;

    private WorkspaceEntity $workspace;

    private InMemoryWorkFolderRepository $folders;

    private InMemorySharePointTreeGateway $gateway;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence'));
        $this->folders = new InMemoryWorkFolderRepository();
        $this->gateway = new InMemorySharePointTreeGateway($this->workspace, self::PATHS);
        $this->log = [];
    }

    public function testLEssaiABlancDecritToutEtNEcritRien(): void
    {
        $report = $this->runImport(TreeImportMode::DRY_RUN);

        self::assertCount(6, $report->lines());
        self::assertSame(['to create' => 6], $report->folderCounts());
        self::assertSame(['to bind' => 6], $report->bindingCounts());
        self::assertFalse($report->hasProblems());
        self::assertSame(0, $this->folders->count(), 'nothing is created');
        self::assertSame([], $this->gateway->bindings, 'nothing is bound');
        self::assertSame("Orange Côte d'Ivoire / Campagne Tabaski 2026 / Tournage", $report->lines()[2]->label);
        self::assertCount(7, $this->log, 'one log line per folder, after the header');
    }

    public function testLImportCreeEtLieParentsDAbordPuisNeCreePlusRien(): void
    {
        $first = $this->runImport(TreeImportMode::APPLY);

        self::assertSame(['created' => 6], $first->folderCounts());
        self::assertSame(['bound' => 6], $first->bindingCounts());
        self::assertSame(6, $this->folders->count());
        self::assertCount(6, $this->gateway->bindings);
        $tournage = $this->folder('Tournage');
        self::assertSame(WorkFolderType::PROJECT, $tournage->getType());
        self::assertSame('Campagne Tabaski 2026', $tournage->getParent()?->getName());
        self::assertSame("Orange Côte d'Ivoire", $tournage->getRootClient()?->getName());
        self::assertSame(WorkFolderType::CLIENT, $this->folder('Ecobank')->getType());
        self::assertNull($this->folder('Ecobank')->getParent());
        self::assertFalse($this->gateway->bindings[0]->includesSubfolders(), 'bindings never take the subfolders');
        self::assertSame('/Clients/Orange/Tabaski 2026/Tournage', $this->gateway->bindings[2]->getDisplayPath());
        self::assertSame([], $this->gateway->synchronized, 'no sync without --sync');

        $second = $this->runImport(TreeImportMode::APPLY);

        self::assertSame(['exists' => 6], $second->folderCounts());
        self::assertSame(['already bound' => 6], $second->bindingCounts());
        self::assertSame(6, $this->folders->count(), 'the second run creates nothing');
        self::assertCount(6, $this->gateway->bindings, 'the second run binds nothing');
    }

    public function testUnDossierExistantEstReconnuSansSaCasseEtJamaisRenomme(): void
    {
        $service = new WorkFolderService($this->folders);
        $service->create($this->workspace, WorkFolderType::CLIENT, 'ECOBANK', $this->owner);

        $report = $this->runImport(TreeImportMode::APPLY);

        self::assertSame(['created' => 5, 'exists' => 1], $report->folderCounts());
        self::assertSame('ECOBANK', $this->folder('ECOBANK')->getName(), 'the existing folder keeps its name');
        self::assertSame('ECOBANK', $this->folder('40 ans')->getParent()?->getName());
    }

    public function testUneLiaisonQuiCouvreDejaLeCheminBloqueLaLigne(): void
    {
        // The test folder « Veilles », bound to the root of the library with its subfolders.
        $veilles = (new WorkFolderService($this->folders))
            ->create($this->workspace, WorkFolderType::CLIENT, 'Veilles', $this->owner);
        $this->gateway->alreadyBound($veilles, '/', true);

        $dryRun = $this->runImport(TreeImportMode::DRY_RUN);

        self::assertTrue($dryRun->hasProblems());
        self::assertSame(['blocked' => 6], $dryRun->bindingCounts());
        self::assertStringContainsString(
            'folder "Veilles" bound to / with its subfolders',
            $dryRun->lines()[0]->detail,
        );

        $apply = $this->runImport(TreeImportMode::APPLY);

        self::assertSame(['created' => 6], $apply->folderCounts(), 'folders are still created');
        self::assertSame(['blocked' => 6], $apply->bindingCounts(), 'nothing is bound over an existing import');
        self::assertCount(1, $this->gateway->bindings);
    }

    public function testUnCheminAbsentDeLaBibliothequeEstUneErreurSurSaLigneSeulement(): void
    {
        $paths = array_values(array_diff(self::PATHS, ['/Clients/Ecobank/40 ans']));
        $gateway = new InMemorySharePointTreeGateway($this->workspace, $paths);

        $report = $this->runImport(TreeImportMode::APPLY, $gateway);

        self::assertSame(['created' => 6], $report->folderCounts());
        self::assertSame(['bound' => 5, 'error' => 1], $report->bindingCounts());
        self::assertStringContainsString(
            'SharePoint folder not found: /Clients/Ecobank/40 ans',
            $report->lines()[5]->detail,
        );
        self::assertTrue($report->hasProblems());
    }

    public function testAvecSyncChaqueLiaisonRecoitSaSourceEtSaPremiereSynchronisation(): void
    {
        $report = $this->runImport(TreeImportMode::APPLY_AND_SYNC);

        self::assertSame(['bound' => 6], $report->bindingCounts());
        self::assertCount(6, $this->gateway->synchronized);
        self::assertSame('Tournage', $this->gateway->synchronized[2]->getDisplayName());
        self::assertStringContainsString('source preparing', $report->lines()[0]->detail);
    }

    public function testUnDossierDuMauvaisTypeEstSignaleEtLaisseTelQuel(): void
    {
        (new WorkFolderService($this->folders))
            ->create($this->workspace, WorkFolderType::CLIENT, 'Acme', $this->owner);
        $project = (new WorkFolderService($this->folders))->create(
            $this->workspace,
            WorkFolderType::PROJECT,
            'Orange Côte d\'Ivoire',
            $this->owner,
            parent: $this->folder('Acme'),
        );
        self::assertNotNull($project);

        $context = $this->context($this->gateway);
        $report = $this->importer()->run($context, TreeImportMode::APPLY, $this->logger());

        // The root client "Orange" does not exist at the root: it is created; the project under Acme is untouched.
        self::assertSame(['created' => 6], $report->folderCounts());
        self::assertSame(8, $this->folders->count());
    }

    private function runImport(TreeImportMode $mode, ?InMemorySharePointTreeGateway $gateway = null): TreeImportReport
    {
        return $this->importer()->run($this->context($gateway ?? $this->gateway), $mode, $this->logger());
    }

    private function context(InMemorySharePointTreeGateway $gateway): TreeImportContext
    {
        $tree = (new TreeDefinitionReader())->read(self::FIXTURE);

        return new TreeImportContext($tree, $this->workspace, $this->owner, $gateway);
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

    private function logger(): \Closure
    {
        return function (string $line): void {
            $this->log[] = $line;
        };
    }

    private function folder(string $name): WorkFolderEntity
    {
        foreach ($this->folders as $folder) {
            if ($folder->getName() === $name) {
                return $folder;
            }
        }
        self::fail('No folder named ' . $name);
    }
}
