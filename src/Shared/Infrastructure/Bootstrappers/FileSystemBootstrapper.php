<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Aws\S3\S3Client;
use Easy\Container\Attributes\Inject;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\FileSystem\Adapters\LocalCdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\LocalFileSystemAdapter;
use Shared\Infrastructure\FileSystem\Adapters\S3CdnAdapter;
use Shared\Infrastructure\FileSystem\Cdn;
use Shared\Infrastructure\FileSystem\CdnAdapterCollection;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\FileSystem;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3StorageFactory;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorage;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;

class FileSystemBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ContainerInterface $container,
        #[Inject('config.dirs.root')]
        private string $rootDir,
        #[Inject('config.dirs.private_uploads')]
        private string $privateUploadsDir,
        #[Inject('config.dirs.private_embeddings')]
        private string $privateEmbeddingsDir,
        #[Inject('config.storage')]
        private array $storage = [],
    ) {
    }

    /** @inheritDoc */
    public function bootstrap(): void
    {
        $configuration = new ObjectStorageConfiguration($this->storage);

        // Both adapters are always known: a file is read from the storage
        // recorded with it, whatever the storage selected today (US-074).
        $collection = new CdnAdapterCollection($this->container);
        $collection->add(LocalCdnAdapter::LOOKUP_KEY, LocalCdnAdapter::class);
        $collection->add(S3CdnAdapter::LOOKUP_KEY, S3CdnAdapter::class);

        $this->app
            ->set(ObjectStorageConfiguration::class, $configuration)
            ->set(FileSystemInterface::class, $this->getFs())
            ->set(
                PrivateStorageInterface::class,
                $this->getPrivateUploadsFs($configuration)
            )
            ->set(
                PrivateEmbeddingStorageInterface::class,
                $this->getPrivateEmbeddingsFs($configuration)
            )
            ->set(CdnAdapterCollectionInterface::class, $collection)
            ->set(CdnInterface::class, Cdn::class);
    }

    private function getFs(): FileSystemInterface
    {
        // Set default directory visibility to PUBLIC for web server access (especially important for cPanel)
        $visibilityConverter = new PortableVisibilityConverter(
            defaultForDirectories: Visibility::PUBLIC
        );

        $adapter = new LocalFileSystemAdapter(
            $this->rootDir,
            visibility: $visibilityConverter,
            linkHandling: LocalFilesystemAdapter::SKIP_LINKS,
        );

        return new FileSystem($adapter);
    }

    private function getPrivateUploadsFs(
        ObjectStorageConfiguration $configuration,
    ): PrivateStorageInterface {
        if ($configuration->usesObjectStorage()) {
            return new PrivateStorage($this->objectStorage()->adapter(
                $configuration,
                ObjectStorageConfiguration::PREFIX_PRIVATE_UPLOADS,
            ));
        }

        $legacy = $this->legacyPrivateObjectStorage();
        if ($legacy !== null) {
            return $legacy;
        }

        return new PrivateStorage(
            $this->createPrivateAdapter($this->privateUploadsDir)
        );
    }

    /**
     * Deprecated: PRIVATE_STORAGE_DRIVER=s3 put the private files only in a
     * bucket, at its root, with the credentials of the default AWS chain. It
     * still applies when STORAGE_DRIVER is not s3, so that a server or a test
     * script configured that way keeps reading the same objects. Use
     * STORAGE_DRIVER=s3 and the S3_* variables instead.
     */
    private function legacyPrivateObjectStorage(): ?PrivateStorageInterface
    {
        if ((string) env('PRIVATE_STORAGE_DRIVER', 'local') !== 's3') {
            return null;
        }

        $bucket = trim((string) env('PRIVATE_STORAGE_S3_BUCKET', ''));
        if ($bucket === '') {
            throw new RuntimeException('PRIVATE_STORAGE_S3_BUCKET is required.');
        }

        $options = [
            'version' => 'latest',
            'region' => (string) env('PRIVATE_STORAGE_S3_REGION', 'eu-west-2'),
            'use_path_style_endpoint' => filter_var(
                env('PRIVATE_STORAGE_S3_PATH_STYLE', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ];
        $endpoint = (string) env('PRIVATE_STORAGE_S3_ENDPOINT', '');
        if ($endpoint !== '') {
            $host = parse_url($endpoint, PHP_URL_HOST);
            $localTestEndpoint = strtolower((string) env('ENVIRONMENT', 'install')) === 'test'
                && in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
                && str_starts_with($endpoint, 'http://');
            if (!str_starts_with($endpoint, 'https://') && !$localTestEndpoint) {
                throw new RuntimeException('Private object storage requires HTTPS.');
            }
            $options['endpoint'] = $endpoint;
        }

        return new PrivateStorage(
            new AwsS3V3Adapter(new S3Client($options), $bucket),
            ['visibility' => 'private'],
        );
    }

    private function getPrivateEmbeddingsFs(
        ObjectStorageConfiguration $configuration,
    ): PrivateEmbeddingStorageInterface {
        if ($configuration->usesObjectStorage()) {
            return new PrivateEmbeddingStorage($this->objectStorage()->adapter(
                $configuration,
                ObjectStorageConfiguration::PREFIX_PRIVATE_EMBEDDINGS,
            ));
        }

        return new PrivateEmbeddingStorage(
            $this->createPrivateAdapter($this->privateEmbeddingsDir)
        );
    }

    private function objectStorage(): S3StorageFactory
    {
        return new S3StorageFactory(new S3ClientFactory());
    }

    private function createPrivateAdapter(string $directory): LocalFileSystemAdapter
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        @chmod($directory, 0700);

        $visibilityConverter = PortableVisibilityConverter::fromArray([
            'file' => [
                'public' => 0600,
                'private' => 0600,
            ],
            'dir' => [
                'public' => 0700,
                'private' => 0700,
            ],
        ]);

        $adapter = new LocalFileSystemAdapter(
            $directory,
            visibility: $visibilityConverter,
            linkHandling: LocalFilesystemAdapter::SKIP_LINKS,
        );

        return $adapter;
    }
}
