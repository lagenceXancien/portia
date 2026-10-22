<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use Microsoft\Application\TreeImport\SharePointTreeGatewayFactoryInterface;
use Microsoft\Application\TreeImport\TreeBindingPlanner;
use Microsoft\Application\TreeImport\TreeDefinitionReader;
use Microsoft\Application\TreeImport\TreeFolderResolver;
use Microsoft\Application\TreeImport\TreeImportPreparation;
use Microsoft\Application\TreeImport\TreeImportReportPrinter;
use Microsoft\Application\TreeImport\WorkFolderTreeImporter;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\ImportWorkFolderTreeCommand;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\InMemorySharePointTreeGateway;
use Tests\Support\InMemoryWorkFolderRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;

/**
 * Import d'arborescence : la commande liste sans rien écrire, puis crée et
 * lie avec --apply, refuse un compte qui n'est pas le propriétaire, et
 * rend un code d'erreur quand une ligne est bloquée.
 */
final class ImportWorkFolderTreeCommandTest extends TestCase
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

    private UserEntity $member;

    private WorkspaceEntity $workspace;

    private InMemoryWorkFolderRepository $folders;

    private InMemorySharePointTreeGateway $gateway;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence'));
        $this->folders = new InMemoryWorkFolderRepository();
        $this->gateway = new InMemorySharePointTreeGateway($this->workspace, self::PATHS);
    }

    public function testSansApplyLaCommandeListeEtNEcritRien(): void
    {
        $tester = $this->runCommand(['--as' => 'owner@example.test']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('dry-run: in-memory library, 6 folder(s), Agence', $display);
        self::assertStringContainsString('Folders: 6 to create. Bindings: 6 to bind.', $display);
        self::assertStringContainsString('Dry run: nothing was written.', $display);
        self::assertMatchesRegularExpression(
            '/\[\d\d:\d\d:\d\d\] Ecobank: folder to create, binding to bind/',
            $display,
        );
        self::assertSame(0, $this->folders->count());
    }

    public function testAvecApplyLesDossiersSontCreesEtLiesPuisUnSecondPassageNeFaitRien(): void
    {
        $first = $this->runCommand(['--as' => 'owner@example.test', '--apply' => true]);

        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString('Folders: 6 created. Bindings: 6 bound.', $first->getDisplay());
        self::assertSame(6, $this->folders->count());

        $second = $this->runCommand(['--as' => 'owner@example.test', '--apply' => true, '--sync' => true]);

        self::assertSame(0, $second->getStatusCode(), $second->getDisplay());
        self::assertStringContainsString('Folders: 6 exists. Bindings: 6 already bound.', $second->getDisplay());
        self::assertSame(6, $this->folders->count());
        self::assertSame([], $this->gateway->synchronized, 'an existing binding is left alone, even with --sync');
    }

    public function testUnCompteQuiNEstPasLeProprietaireEstRefuse(): void
    {
        $tester = $this->runCommand(['--as' => 'member@example.test', '--apply' => true]);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('must be the owner of the workspace', $tester->getDisplay());
        self::assertSame(0, $this->folders->count());
    }

    public function testUneLigneBloqueeRendUnCodeDErreur(): void
    {
        $veilles = (new WorkFolderService($this->folders))
            ->create($this->workspace, WorkFolderType::CLIENT, 'Veilles', $this->owner);
        $this->gateway->alreadyBound($veilles, '/', true);

        $tester = $this->runCommand(['--as' => 'owner@example.test']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Bindings: 6 blocked.', $tester->getDisplay());
        self::assertStringContainsString('Some folders could not be bound', $tester->getDisplay());
    }

    public function testUneBibliothequeNonConnecteeArreteLaCommandeAvantToutTravail(): void
    {
        $tester = $this->runCommand(['--as' => 'owner@example.test', '--apply' => true], connected: false);

        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('No connected SharePoint site', $tester->getDisplay());
        self::assertSame(0, $this->folders->count());
    }

    /** @param array<string, mixed> $options */
    private function runCommand(array $options, bool $connected = true): CommandTester
    {
        $workspaces = $this->createMock(WorkspaceRepositoryInterface::class);
        $workspaces->method('ofId')->willReturn($this->workspace);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturnCallback(
            fn (Email $email): UserEntity => $email->value === 'owner@example.test' ? $this->owner : $this->member,
        );
        $factory = $this->createMock(SharePointTreeGatewayFactoryInterface::class);
        if ($connected) {
            $factory->method('open')->willReturn($this->gateway);
        } else {
            $factory->method('open')
                ->willThrowException(new RuntimeException('No connected SharePoint site matches "x".'));
        }
        $gateway = $this->gateway;
        $bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $bindings->method('findForWorkspaceWorkFolder')->willReturnCallback(
            static function (Id $workspaceId, $folder) use ($gateway) {
                foreach ($gateway->bindings as $binding) {
                    if ($binding->getWorkFolder() === $folder) {
                        return $binding;
                    }
                }

                return null;
            },
        );
        $command = new ImportWorkFolderTreeCommand(
            new TreeImportPreparation(new TreeDefinitionReader(), $workspaces, $users, $factory),
            new WorkFolderTreeImporter(
                new TreeFolderResolver($this->folders, new WorkFolderService($this->folders)),
                new TreeBindingPlanner($bindings),
            ),
            new TreeImportReportPrinter(),
        );
        $tester = new CommandTester($command);
        $tester->execute(['workspace' => (string) $this->workspace->getId(), 'file' => self::FIXTURE] + $options);

        return $tester;
    }
}
