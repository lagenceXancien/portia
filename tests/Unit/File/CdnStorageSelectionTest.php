<?php

declare(strict_types=1);

namespace Tests\Unit\File;

use League\Flysystem\Visibility;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\FileSystem\Adapters\LocalCdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\SignedUrlAdapterInterface;
use Shared\Infrastructure\FileSystem\Cdn;
use Shared\Infrastructure\FileSystem\CdnAdapterCollection;
use Shared\Infrastructure\FileSystem\Exceptions\AdapterNotFoundException;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;
use Shared\Infrastructure\FileSystem\StorageResolver;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use RuntimeException;

/**
 * US-071 / US-072: the environment selects the storage of new files, and a
 * storage that is not public hands out signed URLs.
 */
final class CdnStorageSelectionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/cdn-selection-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/uploads', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/uploads/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/uploads');
        rmdir($this->directory);
    }

    public function testAdministrationSettingAppliesWhenTheEnvironmentRequiresNothing(): void
    {
        $cdn = new Cdn($this->adapters(), 'local');

        self::assertSame('local', $cdn->getAdapterLookupKey());
        self::assertSame('https://app.example.test/uploads/a.png', $cdn->getUrl('a.png'));
        self::assertSame($cdn->getUrl('a.png'), $cdn->getTemporaryUrl('a.png'), 'a public file needs no signature');
    }

    public function testEnvironmentOverridesTheAdministrationSetting(): void
    {
        $cdn = new Cdn($this->adapters(), 'local', requiredAdapter: 'private-test', signer: $this->signer());

        self::assertSame('private-test', $cdn->getAdapterLookupKey());
    }

    public function testRequiredStorageNeverFallsBackToThePublicDirectory(): void
    {
        $adapters = new CdnAdapterCollection($this->createStub(ContainerInterface::class));
        $adapters->add('local', $this->localAdapter());

        $this->expectException(AdapterNotFoundException::class);

        new Cdn($adapters, 'local', requiredAdapter: 's3');
    }

    public function testPrivateStorageHandsOutSignedUrls(): void
    {
        $signer = $this->signer();
        $cdn = new Cdn($this->adapters(), requiredAdapter: 'private-test', signedUrlTtl: 120, signer: $signer);

        $url = (string) $cdn->getTemporaryUrl('dossier/a.png');

        self::assertStringStartsWith('https://app.example.test/uploads/dossier/a.png?', $url);
        parse_str(substr($url, (int) strpos($url, '?') + 1), $query);
        self::assertTrue($signer->accepts('dossier/a.png', $query));
        self::assertEqualsWithDelta(time() + 120, (int) $query['expires'], 5);
        self::assertSame('https://app.example.test/uploads/dossier/a.png', $cdn->getUrl('dossier/a.png'));
    }

    public function testFilesOfAPrivateStorageAreAlwaysWrittenPrivate(): void
    {
        $cdn = new Cdn($this->adapters(), requiredAdapter: 'private-test', signer: $this->signer());

        $cdn->write('a.txt', 'contenu', ['visibility' => Visibility::PUBLIC]);

        self::assertSame(Visibility::PRIVATE, $cdn->visibility('a.txt'));
    }

    public function testFileIsReadFromTheStorageRecordedWithIt(): void
    {
        $resolver = new StorageResolver(
            $this->adapters(),
            new PrivateStorage($this->localAdapter()),
        );
        (new Cdn($this->adapters(), 'local'))->write('a.txt', 'contenu local');

        self::assertSame('contenu local', $resolver->forKey('local')->read('a.txt'));
        self::assertSame($resolver->forKey('local'), $resolver->forKey('local'));
        self::assertInstanceOf(PrivateStorage::class, $resolver->forKey('private'));

        $this->expectException(RuntimeException::class);
        $resolver->forKey('unknown');
    }

    private function adapters(): CdnAdapterCollection
    {
        $adapters = new CdnAdapterCollection($this->createStub(ContainerInterface::class));
        $adapters->add('local', $this->localAdapter());
        $private = new class ($this->directory, true, 'app.example.test') extends LocalCdnAdapter implements
            SignedUrlAdapterInterface
        {
            #[Override]
            public function storageUrl(string $path, int $ttl, string $disposition): string
            {
                return 'https://storage.example.test/' . $path . '?ttl=' . $ttl . '&disposition=' . $disposition;
            }
        };
        $adapters->add('private-test', $private);

        return $adapters;
    }

    private function localAdapter(): LocalCdnAdapter
    {
        return new LocalCdnAdapter($this->directory, true, 'app.example.test');
    }

    private function signer(): StoredFileUrlSigner
    {
        return new StoredFileUrlSigner(str_repeat('test-only-', 4));
    }
}
