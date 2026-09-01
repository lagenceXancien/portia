<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Easy\Container\Attributes\Inject;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\FileSystem\Adapters\LocalCdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\LocalFileSystemAdapter;
use Shared\Infrastructure\FileSystem\Cdn;
use Shared\Infrastructure\FileSystem\CdnAdapterCollection;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\FileSystem;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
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
    ) {
    }

    /** @inheritDoc */
    public function bootstrap(): void
    {
        $collection = new CdnAdapterCollection($this->container);
        $collection->add(LocalCdnAdapter::LOOKUP_KEY, LocalCdnAdapter::class);

        $this->app
            ->set(FileSystemInterface::class, $this->getFs())
            ->set(
                PrivateStorageInterface::class,
                $this->getPrivateUploadsFs()
            )
            ->set(
                PrivateEmbeddingStorageInterface::class,
                $this->getPrivateEmbeddingsFs()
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

    private function getPrivateUploadsFs(): PrivateStorageInterface
    {
        return new PrivateStorage(
            $this->createPrivateAdapter($this->privateUploadsDir)
        );
    }

    private function getPrivateEmbeddingsFs(): PrivateEmbeddingStorageInterface
    {
        return new PrivateEmbeddingStorage(
            $this->createPrivateAdapter($this->privateEmbeddingsDir)
        );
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
