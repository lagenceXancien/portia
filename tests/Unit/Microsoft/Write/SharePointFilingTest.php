<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\Write;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\Write\LibraryItemFiling;
use Microsoft\Application\Write\SharePointFileSource;
use Microsoft\Application\Write\SharePointFilingRefusedException;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Application\Write\SharePointWritePolicy;
use Microsoft\Application\Write\SharePointWriteResult;
use Microsoft\Application\Write\SharePointWriteService;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\Repositories\SharePointWriteConfirmationRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointWriteConflict;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * « Ranger dans SharePoint » (24/11). Le fichier part sans jeton de
 * confirmation dans le dossier choisi d'une bibliothèque connectée, sans
 * liaison, et un fichier du même nom devient une nouvelle version ; jamais
 * hors de la bibliothèque ni sur un site sans écriture ; une page de
 * l'éditeur part en Word ; les types hors liste sont refusés.
 */
final class SharePointFilingTest extends TestCase
{
    private UserEntity $owner;

    private WorkspaceEntity $workspace;

    private SharePointSiteConnectionEntity $site;

    private SharePointDriveSelectionEntity $drive;

    /** @var list<array{string, string}> the folder and the root each write was checked against */
    private array $checked = [];

    private SharePointWriteAdapterInterface&MockObject $adapter;

    private SharePointWriteOperationRepositoryInterface&MockObject $operations;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence X'));
        $connection = new MicrosoftTenantConnectionEntity($this->workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $this->site = new SharePointSiteConnectionEntity($this->workspace, $connection, 'agencex.sharepoint.com,site,web', 'https://agencex.sharepoint.com/sites/Agence', $urls);
        $this->site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $this->drive = new SharePointDriveSelectionEntity($this->site, 'b!drive', '5. CREA', 'https://agencex.sharepoint.com/sites/Agence/CREA', $urls, 'root-item');
        $this->adapter = $this->createMock(SharePointWriteAdapterInterface::class);
        $this->operations = $this->createMock(SharePointWriteOperationRepositoryInterface::class);
    }

    public function testAFileGoesToTheChosenFolderOfTheLibraryWithoutABinding(): void
    {
        $this->operations->expects(self::once())->method('add');
        $this->adapter->expects(self::once())->method('upload')->with(
            self::anything(),
            self::callback(static fn (SharePointWriteOperationEntity $operation): bool => $operation->getParentItemId() === 'item-orange-tabaski'
                && $operation->getBinding() === null
                && $operation->getDrive()->getDriveId() === 'b!drive'
                && $operation->getTargetName() === 'Visuel Tabaski.png'
                && $operation->getSourceSize() === 10),
            self::anything(),
            self::anything(),
            SharePointWriteConflict::REPLACE,
        )->willReturn(new SharePointWriteResult('item-new', 'etag', 'https://agencex.sharepoint.com/x', 10, null));
        $source = new SharePointFileSource('Visuel Tabaski.png', 'image/png', $this->stream('fake-bytes'));

        $operation = $this->service()->file($this->owner, SharePointWriteTarget::ofDrive($this->drive), $this->context(), $source, 'filing-0123456789abcdef', 'item-orange-tabaski');

        self::assertSame(SharePointWriteState::SUCCEEDED, $operation->getState());
        self::assertSame(hash('sha256', 'fake-bytes'), $operation->getSourceHash());
        // The folder is checked inside the library, from its root, as the person.
        self::assertContains(['item-orange-tabaski', 'root-item'], $this->checked);
    }

    public function testAFolderOutsideTheLibraryIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->adapter->expects(self::never())->method('upload');
        $this->operations->expects(self::never())->method('add');
        $source = new SharePointFileSource('Visuel.png', 'image/png', $this->stream('fake-bytes'));

        $this->expectException(\DomainException::class);
        $this->service(outside: true)->file($this->owner, SharePointWriteTarget::ofDrive($this->drive), $this->context(), $source, 'filing-0123456789abcdef', 'item-elsewhere');
    }

    public function testASiteWithoutDelegatedWritingIsRefused(): void
    {
        $this->site->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $this->adapter->expects(self::never())->method('upload');
        $source = new SharePointFileSource('Visuel.png', 'image/png', $this->stream('fake-bytes'));

        $this->expectException(\DomainException::class);
        $this->service()->file($this->owner, SharePointWriteTarget::ofDrive($this->drive), $this->context(), $source, 'filing-0123456789abcdef', 'item-orange');
    }

    public function testATypeOutsideTheListIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->adapter->expects(self::never())->method('upload');
        $this->operations->expects(self::never())->method('add');
        $source = new SharePointFileSource('script.exe', 'application/octet-stream', $this->stream('MZ'));

        $this->expectException(\DomainException::class);
        $this->service()->file($this->owner, SharePointWriteTarget::ofDrive($this->drive), $this->context(), $source, 'filing-0123456789abcdef');
    }

    public function testAStudioImageLeavesUnderItsTitleWithItsExtension(): void
    {
        $image = new ImageEntity($this->workspace, $this->owner, new Model('fal-ai/image'));
        $image->setTitle(new Title('Visuel Tabaski / final'));
        $image->setOutputFile(new ImageFileEntity(new Storage('local'), new ObjectKey('images/abc.png'), new Url('https://cdn.test/images/abc.png'), new Size(10), new Width(1), new Height(1), new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj')));
        $files = $this->createMock(FileService::class);
        $files->method('getFileStream')->willReturn($this->stream('0123456789'));

        $source = (new LibraryItemFiling($files))->source($image);

        self::assertSame('Visuel Tabaski - final.png', $source->name);
        self::assertSame('image/png', $source->mime);
        self::assertSame(10, $source->size);
    }

    public function testAPageOfTheEditorLeavesAsAWordDocument(): void
    {
        $page = new DocumentEntity($this->workspace, $this->owner, new Model('gpt'), new Title('Brief Orange'));
        $page->setContent(new Content("# Brief\n\nLe contexte de la campagne."));

        $source = (new LibraryItemFiling($this->createMock(FileService::class)))->source($page);

        self::assertSame('Brief Orange.docx', $source->name);
        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $source->mime);
        self::assertGreaterThan(1000, $source->size);
        self::assertSame('PK', (string) fread($source->stream, 2), 'a docx is a zip');
    }

    public function testAnItemWithoutAFileIsRefused(): void
    {
        $image = new ImageEntity($this->workspace, $this->owner, new Model('fal-ai/image'));

        $this->expectException(SharePointFilingRefusedException::class);
        (new LibraryItemFiling($this->createMock(FileService::class)))->source($image);
    }

    private function service(bool $outside = false): SharePointWriteService
    {
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturnCallback(
            function ($context, $drive, string $itemId, string $rootId) use ($outside): SharePointItem {
                $this->checked[] = [$itemId, $rootId];
                if ($outside) {
                    throw new \DomainException('SharePoint item is outside the binding root.');
                }

                return new SharePointItem($itemId, 'Orange', true, 0, null, null, null, 'https://agencex.sharepoint.com/o', null);
            },
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work) => $work());

        return new SharePointWriteService(
            new SharePointWritePolicy($this->createMock(GraphCapabilityGateInterface::class), $browser),
            $this->adapter,
            $this->createMock(SharePointWriteConfirmationRepositoryInterface::class),
            $this->operations,
            $this->createMock(PrivateStorageInterface::class),
            $this->createMock(CdnInterface::class),
            $this->createMock(WorkFolderLinkRepositoryInterface::class),
            $em,
        );
    }

    private function context(): GraphSecurityContext
    {
        $connection = $this->site->getConnection();

        return new GraphSecurityContext(
            $this->workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $connection->getDelegatedClientId(),
            GraphAccessMode::DELEGATED,
            'write',
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
