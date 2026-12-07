<?php

declare(strict_types=1);

namespace Tests\Unit\File;

use File\Domain\Entities\AbstractFileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Storage;
use File\Infrastructure\FileService;
use League\Flysystem\Config;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\StoredFileAccessControl;
use Presentation\Services\StoredFileDelivery;
use Shared\Infrastructure\FileSystem\Adapters\CdnAdapterInterface;
use Shared\Infrastructure\FileSystem\Adapters\LocalCdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\S3CdnAdapter;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\FileSystem;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\StorageResolver;
use User\Domain\Entities\UserEntity;

/**
 * US-106: a file is written, read and deleted where it was asked, never
 * outside its storage, and a download is only handed to who may read it.
 */
final class FileStorageRiskTest extends TestCase
{
    private const SIGNING_KEY = 'test-only-signing-key-0123456789-0123456789';

    private string $webroot;

    protected function setUp(): void
    {
        $this->webroot = sys_get_temp_dir() . '/avatawork-storage-' . bin2hex(random_bytes(6));
        mkdir($this->webroot . '/uploads', 0o755, true);
        file_put_contents($this->webroot . '/outside.txt', 'outside of the storage');
    }

    protected function tearDown(): void
    {
        $this->remove($this->webroot);
    }

    public function testUploadedFileIsWrittenReadAndDeletedInsideTheStorage(): void
    {
        $storage = $this->localStorage();

        $storage->write('workspace-1/report.txt', 'quarterly report');

        self::assertFileExists($this->webroot . '/uploads/workspace-1/report.txt');
        self::assertSame('quarterly report', $storage->read('workspace-1/report.txt'));
        self::assertSame(16, $storage->fileSize('workspace-1/report.txt'));

        $storage->delete('workspace-1/report.txt');

        self::assertFalse($storage->fileExists('workspace-1/report.txt'));
        self::assertFileDoesNotExist($this->webroot . '/uploads/workspace-1/report.txt');
    }

    /** @dataProvider escapingKeys */
    public function testKeyThatLeavesTheStorageIsRefusedForEveryOperation(string $key): void
    {
        $storage = $this->localStorage();

        foreach (
            [
                static fn () => $storage->write($key, 'overwritten'),
                static fn () => $storage->read($key),
                static fn () => $storage->delete($key),
                static fn () => $storage->fileExists($key),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('The key ' . $key . ' left the storage.');
            } catch (PathTraversalDetected) {
                // Expected.
            }
        }

        self::assertSame('outside of the storage', file_get_contents($this->webroot . '/outside.txt'));
    }

    /** @return iterable<string, array{string}> */
    public static function escapingKeys(): iterable
    {
        yield 'parent directory' => ['../outside.txt'];
        yield 'parent directory in the middle' => ['workspace-1/../../outside.txt'];
        yield 'backslash separators' => ['..\\outside.txt'];
        yield 'many levels' => ['a/b/../../../outside.txt'];
    }

    public function testAbsoluteKeyStaysInsideTheStorage(): void
    {
        $storage = $this->localStorage();

        $storage->write('/etc/avatawork-test.txt', 'inside');

        self::assertFileExists($this->webroot . '/uploads/etc/avatawork-test.txt');
        self::assertFileDoesNotExist('/etc/avatawork-test.txt');
    }

    public function testSymbolicLinkPlantedInTheStorageIsNotFollowedWhenListing(): void
    {
        $storage = $this->localStorage();
        $storage->write('workspace-1/kept.txt', 'kept');
        symlink($this->webroot . '/outside.txt', $this->webroot . '/uploads/workspace-1/link.txt');

        $listed = [];
        foreach ($storage->listContents('workspace-1', true) as $item) {
            $listed[] = $item->path();
        }

        self::assertSame(['workspace-1/kept.txt'], $listed);
    }

    public function testPublicAddressOfAFileIsBuiltWithoutDoubledSeparators(): void
    {
        $adapter = new LocalCdnAdapter($this->webroot, true, 'app.example.test/');

        self::assertSame(
            'https://app.example.test/uploads/workspace-1/report.txt',
            $adapter->getUrl('//workspace-1///report.txt'),
        );
    }

    public function testPrivateFileIsReadAndDeletedInThePrivateStorageOnly(): void
    {
        $public = $this->createMock(CdnInterface::class);
        $public->expects(self::never())->method('read');
        $public->expects(self::never())->method('delete');
        $private = $this->createMock(PrivateStorageInterface::class);
        $private->method('read')->with('user-1/contract.pdf')->willReturn('private contract');
        $private->method('fileExists')->willReturn(true);
        $private->expects(self::once())->method('delete')->with('user-1/contract.pdf');
        $service = new FileService($public, $private);
        $file = $this->file(PrivateStorageInterface::LOOKUP_KEY, 'user-1/contract.pdf');

        self::assertSame('private contract', $service->getFileContents($file));
        $service->delete($file);
    }

    public function testDeletingAFileThatIsAlreadyGoneIsNotAnError(): void
    {
        $public = $this->createMock(CdnInterface::class);
        $public->method('getAdapterLookupKey')->willReturn(LocalCdnAdapter::LOOKUP_KEY);
        $public->method('fileExists')->willReturn(false);
        $public->expects(self::never())->method('delete');

        (new FileService($public, $this->createStub(PrivateStorageInterface::class)))
            ->delete($this->file(LocalCdnAdapter::LOOKUP_KEY, 'workspace-1/gone.png'));
    }

    public function testFileIsDeletedInTheStorageRecordedWithItNotInTheCurrentOne(): void
    {
        // The application now writes to the bucket; this file was written on
        // the local disk before the switch.
        $current = $this->createMock(CdnInterface::class);
        $current->method('getAdapterLookupKey')->willReturn(S3CdnAdapter::LOOKUP_KEY);
        $current->expects(self::never())->method('delete');
        $recorded = $this->createMock(FilesystemOperator::class);
        $recorded->method('fileExists')->willReturn(true);
        $recorded->expects(self::once())->method('delete')->with('workspace-1/old.png');
        $resolver = $this->createMock(StorageResolver::class);
        $resolver->method('forKey')->with(LocalCdnAdapter::LOOKUP_KEY)->willReturn($recorded);

        (new FileService($current, $this->createStub(PrivateStorageInterface::class), $resolver))
            ->delete($this->file(LocalCdnAdapter::LOOKUP_KEY, 'workspace-1/old.png'));
    }

    /** A deletion recorded before its database row was removed resumes in the storage it names. */
    public function testRecordedObjectIsDeletedInTheStorageItNames(): void
    {
        $current = $this->createMock(CdnInterface::class);
        $current->method('getAdapterLookupKey')->willReturn(S3CdnAdapter::LOOKUP_KEY);
        $current->method('fileExists')->willReturn(true);
        $current->expects(self::once())->method('delete')->with('workspace-1/new.png');
        $recorded = $this->createMock(FilesystemOperator::class);
        $recorded->method('fileExists')->willReturn(true);
        $recorded->expects(self::once())->method('delete')->with('workspace-1/old.png');
        $private = $this->createMock(PrivateStorageInterface::class);
        $private->method('fileExists')->willReturn(true);
        $private->expects(self::once())->method('delete')->with('user-1/contract.pdf');
        $resolver = $this->createMock(StorageResolver::class);
        $resolver->expects(self::once())->method('forKey')->with(LocalCdnAdapter::LOOKUP_KEY)->willReturn($recorded);
        $service = new FileService($current, $private, $resolver);

        $service->deleteRecordedObject(LocalCdnAdapter::LOOKUP_KEY, 'workspace-1/old.png');
        $service->deleteRecordedObject(S3CdnAdapter::LOOKUP_KEY, 'workspace-1/new.png');
        $service->deleteRecordedObject(PrivateStorageInterface::LOOKUP_KEY, 'user-1/contract.pdf');
    }

    public function testMissingFileIsReportedWhenRead(): void
    {
        $this->expectException(UnableToReadFile::class);

        $this->localStorage()->read('workspace-1/never-written.txt');
    }

    /** @dataProvider unsafeDownloadPaths */
    public function testUnsafeDownloadPathIsRefusedBeforeAnyLookup(string $path): void
    {
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->expects(self::never())->method('canRead');
        $adapters = $this->createMock(CdnAdapterCollectionInterface::class);
        $adapters->expects(self::never())->method('get');

        self::assertNull($this->delivery($adapters, $access)->storageUrl($path, [], $this->createStub(UserEntity::class)));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeDownloadPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'parent directory' => ['../secret.txt'];
        yield 'encoded parent directory' => ['a/%2e%2e/secret.txt'];
        yield 'current directory' => ['a/./b.png'];
        yield 'backslash' => ['a\\b.png'];
        yield 'null byte' => ["a/b.png\0.txt"];
        yield 'too long' => [str_repeat('a', 513)];
    }

    public function testDownloadIsRefusedToWhoMayNotReadTheFile(): void
    {
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->willReturn(false);
        $adapters = $this->createMock(CdnAdapterCollectionInterface::class);
        $adapters->expects(self::never())->method('get');

        self::assertNull(
            $this->delivery($adapters, $access)->storageUrl('workspace-1/report.pdf', [], $this->createStub(UserEntity::class)),
        );
    }

    public function testAuthorizedDownloadGetsAShortLivedStorageAddress(): void
    {
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->with(self::anything(), 'workspace-1/report.pdf')->willReturn(true);

        $url = $this->delivery($this->adapters('inline'), $access)
            ->storageUrl('/workspace-1//report.pdf', [], $this->createStub(UserEntity::class));

        self::assertSame('https://storage.example.test/signed/workspace-1/report.pdf?ttl=300', $url);
    }

    /** @dataProvider activeContent */
    public function testActiveContentIsDownloadedNeverDisplayed(string $name): void
    {
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->willReturn(true);

        $url = $this->delivery($this->adapters('attachment'), $access)
            ->storageUrl('workspace-1/' . $name, [], $this->createStub(UserEntity::class));

        self::assertNotNull($url);
    }

    /** @return iterable<string, array{string}> */
    public static function activeContent(): iterable
    {
        yield 'html' => ['page.html'];
        yield 'svg' => ['logo.SVG'];
        yield 'php' => ['shell.php'];
        yield 'javascript' => ['script.mjs'];
        yield 'xml' => ['feed.xml'];
    }

    public function testSignedAddressOpensTheFileWithoutASessionAndOnlyThatFile(): void
    {
        $signer = new StoredFileUrlSigner(self::SIGNING_KEY);
        parse_str($signer->query('workspace-1/report.pdf', 300), $query);
        $access = $this->createMock(StoredFileAccessControl::class);
        $access->method('canRead')->willReturn(false);

        $delivery = $this->delivery($this->adapters('inline'), $access);

        self::assertNotNull($delivery->storageUrl('workspace-1/report.pdf', $query, null));
        // The same signature does not open another file.
        $other = $this->createMock(CdnAdapterCollectionInterface::class);
        $other->expects(self::never())->method('get');
        self::assertNull($this->delivery($other, $access)->storageUrl('workspace-2/other.pdf', $query, null));
    }

    public function testLocalStorageHandsOutNoStorageAddress(): void
    {
        $adapters = $this->createMock(CdnAdapterCollectionInterface::class);
        $adapters->expects(self::never())->method('get');
        $delivery = new StoredFileDelivery(
            $adapters,
            new ObjectStorageConfiguration(['driver' => 'local']),
            new StoredFileUrlSigner(self::SIGNING_KEY),
            $this->createStub(StoredFileAccessControl::class),
        );

        self::assertNull($delivery->storageUrl('workspace-1/report.pdf', [], $this->createStub(UserEntity::class)));
    }

    private function localStorage(): FileSystem
    {
        return new FileSystem(new LocalCdnAdapter($this->webroot, true, 'app.example.test'));
    }

    private function file(string $storage, string $key): AbstractFileEntity
    {
        $file = $this->createStub(AbstractFileEntity::class);
        $file->method('getStorage')->willReturn(new Storage($storage));
        $file->method('getObjectKey')->willReturn(new ObjectKey($key));

        return $file;
    }

    /** Adapter collection whose bucket adapter answers a signed address. */
    private function adapters(string $expectedDisposition): CdnAdapterCollectionInterface
    {
        $adapter = $this->createMock(S3CdnAdapter::class);
        $adapter->method('fileExists')->willReturn(true);
        $adapter->method('storageUrl')->willReturnCallback(
            static function (string $key, int $ttl, string $disposition) use ($expectedDisposition): string {
                self::assertSame($expectedDisposition, $disposition);

                return 'https://storage.example.test/signed/' . $key . '?ttl=' . $ttl;
            },
        );
        $adapters = $this->createMock(CdnAdapterCollectionInterface::class);
        $adapters->method('get')->with(S3CdnAdapter::LOOKUP_KEY)->willReturn($adapter);

        return $adapters;
    }

    private function delivery(CdnAdapterCollectionInterface $adapters, StoredFileAccessControl $access): StoredFileDelivery
    {
        $storage = new ObjectStorageConfiguration([
            'driver' => 's3',
            's3' => ['bucket' => 'avatawork-files', 'region' => 'eu-west-3', 'signed_url_ttl' => 300],
        ]);

        return new StoredFileDelivery($adapters, $storage, new StoredFileUrlSigner(self::SIGNING_KEY), $access);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
