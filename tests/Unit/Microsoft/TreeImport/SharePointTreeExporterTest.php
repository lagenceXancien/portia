<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointPage;
use Microsoft\Application\TreeImport\SharePointTarget;
use Microsoft\Application\TreeImport\SharePointTreeExporter;
use Microsoft\Application\TreeImport\SharePointWorkspaceConnectionLocator;
use Microsoft\Application\TreeImport\TreeDefinitionReader;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\ExportWorkFolderTreeCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\InMemorySharePointTreeGateway;
use Tests\Support\TemporaryDirectory;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;

/**
 * Export d'arborescence : les dossiers d'une bibliothèque, lus page par
 * page, deviennent le squelette du fichier que l'import sait relire.
 */
final class SharePointTreeExporterTest extends TestCase
{
    private UserEntity $owner;

    private WorkspaceEntity $workspace;

    private SharePointTarget $target;

    private string $root = '';

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence'));
        $library = new InMemorySharePointTreeGateway($this->workspace, []);
        $this->target = new SharePointTarget($library->site, $library->drive, new GraphSecurityContext(
            $this->workspace->getId(),
            $library->site->getConnection()->getId(),
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            GraphAccessMode::DELEGATED,
            'tree_import',
            new MicrosoftObjectId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
        ));
        $this->root = sys_get_temp_dir() . '/avatawork-tree-export-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    public function testLesDossiersDeLaBibliothequeDeviennentUnArbreQueLImportRelit(): void
    {
        $tree = (new SharePointTreeExporter($this->browser()))->export($this->target, '/Clients', 3);

        self::assertSame('https://tenant.sharepoint.com/sites/team', $tree['site']);
        self::assertSame('drive-id', $tree['drive']);
        self::assertSame(
            ['Ecobank', 'Orange'],
            array_column($tree['folders'], 'name'),
            'sorted by name, files left out',
        );
        self::assertSame('client', $tree['folders'][1]['type']);
        self::assertSame('/Clients/Orange', $tree['folders'][1]['sharepoint_path']);
        $orange = $tree['folders'][1]['children'];
        self::assertSame(['Identité visuelle', 'Tabaski 2026'], array_column($orange, 'name'), 'both pages are read');
        self::assertSame('project', $orange[1]['type']);
        self::assertSame('/Clients/Orange/Tabaski 2026/Tournage', $orange[1]['children'][0]['sharepoint_path']);
        self::assertArrayNotHasKey('children', $tree['folders'][0], 'a client without projects has no children key');

        $file = $this->root . '/tree.json';
        file_put_contents($file, json_encode($tree));
        $read = (new TreeDefinitionReader())->read($file);
        self::assertSame(5, $read->count(), 'the import reads the export as it is');
    }

    public function testLaProfondeurLimiteLaLecture(): void
    {
        $tree = (new SharePointTreeExporter($this->browser()))->export($this->target, '/Clients', 1);

        self::assertArrayNotHasKey('children', $tree['folders'][1]);
    }

    public function testLaCommandeEcritLeFichierEtNeTouchePasAPortia(): void
    {
        $workspaces = $this->createMock(WorkspaceRepositoryInterface::class);
        $workspaces->method('ofId')->willReturn($this->workspace);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturn($this->owner);
        $command = new ExportWorkFolderTreeCommand(
            $workspaces,
            $users,
            $this->locator(),
            new SharePointTreeExporter($this->browser()),
        );
        $file = $this->root . '/export.json';

        $tester = new CommandTester($command);
        $tester->execute([
            'workspace' => (string) $this->workspace->getId(),
            '--as' => 'owner@example.test',
            '--root' => '/Clients',
            '--output' => $file,
        ]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('5 folder(s) written to ' . $file, $tester->getDisplay());
        $decoded = json_decode((string) file_get_contents($file), true);
        self::assertSame('Orange', $decoded['folders'][1]['name']);
    }

    /** The real locator over repositories that know one connection, one site, one library and the owner's identity. */
    private function locator(): SharePointWorkspaceConnectionLocator
    {
        $connection = $this->target->site->getConnection();
        $connection->configureGraphApplications(
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $this->workspace,
            $connection,
            $this->owner,
            new MicrosoftObjectId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
        );
        $connections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('listForWorkspace')->willReturn([$connection]);
        $sites = $this->createMock(SharePointSiteConnectionRepositoryInterface::class);
        $sites->method('listForWorkspaceConnection')->willReturn([$this->target->site]);
        $drives = $this->createMock(SharePointDriveSelectionRepositoryInterface::class);
        $drives->method('findForWorkspaceSite')->willReturn($this->target->drive);
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);

        return new SharePointWorkspaceConnectionLocator($connections, $sites, $drives, $identities);
    }

    /**
     * A library: /Clients with Orange (Tabaski 2026 with Tournage, Identité
     * visuelle) and Ecobank, plus a file to ignore; Orange's children come
     * in two pages.
     */
    private function browser(): SharePointBrowserInterface
    {
        $folder = static fn (string $id, string $name, ?string $parent): SharePointItem
            => new SharePointItem($id, $name, true, 0, null, null, null, 'https://tenant.test/' . $name, $parent);
        $file = new SharePointItem('file-1', 'brief.pdf', false, 10, null, null, null, 'https://tenant.test/f', 'c');
        $clients = [$folder('orange', 'Orange', 'clients'), $file, $folder('ecobank', 'Ecobank', 'clients')];
        $pages = [
            'root|' => new SharePointPage([$folder('clients', 'Clients', 'root')], null, 'c1'),
            'clients|' => new SharePointPage($clients, null, 'c2'),
            'orange|' => new SharePointPage([$folder('tabaski', 'Tabaski 2026', 'orange')], 'next', 'c3'),
            'orange|next' => new SharePointPage([$folder('identite', 'Identité visuelle', 'orange')], null, 'c4'),
            'tabaski|' => new SharePointPage([$folder('tournage', 'Tournage', 'tabaski')], null, 'c5'),
        ];
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('root')->willReturn($folder('root', 'root', null));
        $browser->method('children')->willReturnCallback(
            static fn ($context, $drive, ?string $parentId, ?string $continuation): SharePointPage
                => $pages[$parentId . '|' . $continuation] ?? new SharePointPage([], null, 'empty'),
        );

        return $browser;
    }
}
