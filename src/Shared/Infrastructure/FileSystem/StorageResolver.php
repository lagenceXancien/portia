<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem;

use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Shared\Infrastructure\FileSystem\Exceptions\AdapterNotFoundException;

/**
 * Finds the storage that holds a file from the lookup key recorded with it
 * ("private", "local", "s3"...). The key of the file decides, not the adapter
 * selected today: files written before a change of storage stay readable
 * and erasable until they are migrated (US-074).
 */
class StorageResolver
{
    /** @var array<string, FilesystemOperator> */
    private array $storages = [];

    public function __construct(
        private CdnAdapterCollectionInterface $adapters,
        private PrivateStorageInterface $privateStorage,
    ) {
    }

    public function forKey(string $lookupKey): FilesystemOperator
    {
        if ($lookupKey === PrivateStorageInterface::LOOKUP_KEY) {
            return $this->privateStorage;
        }

        if (!isset($this->storages[$lookupKey])) {
            $this->storages[$lookupKey] = new FileSystem($this->adapter($lookupKey));
        }

        return $this->storages[$lookupKey];
    }

    private function adapter(string $lookupKey): Adapters\CdnAdapterInterface
    {
        try {
            return $this->adapters->get($lookupKey);
        } catch (AdapterNotFoundException $exception) {
            throw new RuntimeException('Unknown file storage adapter.', previous: $exception);
        }
    }
}
