<?php

declare(strict_types=1);

namespace File\Infrastructure;

use File\Domain\Entities\AbstractFileEntity;
use League\Flysystem\FilesystemOperator;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\StorageResolver;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

class FileService
{
    public function __construct(
        private CdnInterface $cdn,
        private PrivateStorageInterface $privateStorage,
        private ?StorageResolver $storages = null,
    ) {
    }

    public function getFileContents(AbstractFileEntity $file): string
    {
        return $this->storageFor($file)->read($file->getObjectKey()->value);
    }
    /** @return resource */
    public function getFileStream(AbstractFileEntity $file)
    {
        return $this->storageFor($file)->readStream($file->getObjectKey()->value);
    }

    public function delete(AbstractFileEntity $file): void
    {
        $storage = $this->storageFor($file);
        $path = $file->getObjectKey()->value;

        if ($storage->fileExists($path)) {
            $storage->delete($path);
        }
    }

    /** Resume a server-recorded deletion after its database reference was removed. */
    public function deleteRecordedObject(string $storageName, string $path): void
    {
        $storage = $this->storageForKey($storageName);
        if ($storage->fileExists($path)) { $storage->delete($path); }
    }

    private function storageFor(AbstractFileEntity $file): FilesystemOperator
    {
        return $this->storageForKey($file->getStorage()->value);
    }

    private function storageForKey(string $key): FilesystemOperator
    {
        if ($key === PrivateStorageInterface::LOOKUP_KEY) {
            return $this->privateStorage;
        }

        // A file stays in the storage recorded with it until it is migrated:
        // the adapter selected today is only the one new files go to.
        if ($this->storages !== null && $key !== $this->cdn->getAdapterLookupKey()) {
            return $this->storages->forKey($key);
        }

        return $this->cdn;
    }
}
