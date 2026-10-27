<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointPage;
use Microsoft\Application\TreeImport\SharePointTarget;
use Microsoft\Application\TreeImport\SharePointTreeReader;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemorySharePointTreeGateway;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain et SharePoint, lot 3 : la lecture des dossiers d'une
 * bibliothèque, niveau par niveau, sans les fichiers, en suivant les pages
 * de Graph, et bornée.
 */
final class SharePointTreeReaderTest extends TestCase
{
    private SharePointTarget $target;

    /** @var array<string, list<SharePointItem>> Children by parent id */
    private array $library = [];

    protected function setUp(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Agence'));
        $gateway = new InMemorySharePointTreeGateway($workspace);
        $connection = $gateway->site->getConnection();
        $this->target = new SharePointTarget($gateway->drive, new GraphSecurityContext(
            $workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $gateway->drive->getSite()->getConnection()->getDelegatedClientId()
                ?? new \Microsoft\Domain\ValueObjects\MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            GraphAccessMode::DELEGATED,
            'tree_import',
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        ));
        $this->library = [
            'root' => [$this->folder('crea', 'Pôle Créa', 'root'), $this->file('readme', 'root'), $this->folder('digital', 'Pôle Digital', 'root')],
            'crea' => [$this->folder('orange', 'Orange', 'crea')],
            'orange' => [$this->folder('tabaski', 'Tabaski 2026', 'orange')],
            'tabaski' => [$this->folder('tournage', 'Tournage', 'tabaski')],
            'digital' => [],
        ];
    }

    public function testFoldersAreReadLevelByLevelWithoutTheFiles(): void
    {
        $tree = (new SharePointTreeReader($this->browser()))->read($this->target, 2);

        self::assertSame(2, $tree->depth);
        self::assertFalse($tree->truncated);
        self::assertCount(2, $tree->folders);
        self::assertSame('Pôle Créa', $tree->folders[0]->name);
        self::assertSame('/Pôle Créa', $tree->folders[0]->path);
        self::assertSame('/Pôle Créa/Orange', $tree->folders[0]->children[0]->path);
        self::assertSame([], $tree->folders[0]->children[0]->children, 'the third level is not read');
        self::assertSame([], $tree->folders[1]->children);
    }

    public function testThePagesOfGraphAreFollowed(): void
    {
        $this->library['root'] = [$this->folder('crea', 'Pôle Créa', 'root')];
        $this->library['root-page-2'] = [$this->folder('digital', 'Pôle Digital', 'root')];

        $tree = (new SharePointTreeReader($this->browser(paged: true)))->read($this->target, 1);

        self::assertSame(['Pôle Créa', 'Pôle Digital'], array_map(static fn ($folder) => $folder->name, $tree->folders));
    }

    public function testTheReadingStopsAtTheDepthCapAndSaysWhenItIsCutShort(): void
    {
        $many = [];
        for ($i = 0; $i < SharePointTreeReader::MAX_FOLDERS + 1; $i++) {
            $many[] = $this->folder('f' . $i, 'Folder ' . $i, 'root');
        }
        $this->library['root'] = $many;

        $tree = (new SharePointTreeReader($this->browser()))->read($this->target, 9);

        self::assertSame(SharePointTreeReader::MAX_DEPTH, $tree->depth);
        self::assertTrue($tree->truncated);
        self::assertCount(SharePointTreeReader::MAX_FOLDERS, $tree->folders);
    }

    private function browser(bool $paged = false): SharePointBrowserInterface
    {
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('root')->willReturn($this->folder('root', 'Documents', null));
        $browser->method('children')->willReturnCallback(
            function ($context, $drive, ?string $parentId, ?string $continuation) use ($paged): SharePointPage {
                $key = $continuation ?? $parentId ?? 'root';
                $next = $paged && $key === 'root' ? 'root-page-2' : null;

                return new SharePointPage($this->library[$key] ?? [], $next, 'corr');
            },
        );

        return $browser;
    }

    private function folder(string $id, string $name, ?string $parent): SharePointItem
    {
        return new SharePointItem($id, $name, true, 0, null, null, null, 'https://tenant.sharepoint.com/' . $id, $parent);
    }

    private function file(string $id, string $parent): SharePointItem
    {
        return new SharePointItem($id, $id . '.docx', false, 10, null, null, null, 'https://tenant.sharepoint.com/' . $id, $parent);
    }
}
