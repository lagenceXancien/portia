<?php

declare(strict_types=1);

namespace File\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Easy\Container\Attributes\Inject;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use Shared\Infrastructure\FileSystem\ObjectStorage\FileCopier;
use Shared\Infrastructure\FileSystem\ObjectStorage\MigrationJournal;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3StorageFactory;

/**
 * Moves the files of the local disk to the object storage, and back
 * (US-074). Three areas: public uploads, private uploads, private
 * embeddings. Every file is copied, read back and compared before its record
 * changes; a source is deleted only on request, once its copy is proven.
 */
class ObjectStorageMigrationService
{
    public const TO_OBJECT_STORAGE = 'to-s3';
    public const TO_LOCAL_DISK = 'to-local';

    public const AREAS = ['uploads', 'private-uploads', 'private-embeddings'];

    private const LOCAL_KEY = 'local';
    private const OBJECT_KEY = 's3';

    /** Files of the web server and of the tools, never user files. */
    private const IGNORED = '#(^|/)(\.htaccess|\.gitignore|\.gitkeep|index\.html|\.storage-check/.*)$#';

    /** @param array<string, string> $directories The "config.dirs" array. */
    public function __construct(
        private ObjectStorageConfiguration $configuration,
        private S3StorageFactory $objectStorage,
        private FileCopier $copier,
        #[Inject('config.dirs')]
        private array $directories,
    ) {
    }

    /**
     * @param array{direction: string, execute: bool, delete_source: bool, limit: int} $options
     */
    public function migrate(string $area, array $options, Connection $connection, MigrationJournal $journal): void
    {
        $toObjectStorage = $options['direction'] === self::TO_OBJECT_STORAGE;
        $source = $toObjectStorage ? $this->local($area) : $this->remote($area);
        $target = $toObjectStorage ? $this->remote($area) : $this->local($area);

        $processed = 0;
        foreach ($this->paths($source) as $path) {
            if ($options['limit'] > 0 && $processed >= $options['limit']) {
                break;
            }

            $result = $this->copier->copy($source, $target, $path, $options['execute']);
            $result['records'] = $this->relocate($area, $path, $result['status'], $options, $connection);
            $result['source_deleted'] = $this->release($source, $path, $result['status'], $options);
            $journal->record($result['status'], ['area' => $area, 'path' => $path] + $result);
            $processed++;
        }
    }

    /**
     * File records that still point to the storage being left, once the
     * migration is over: their file was not found in the source.
     *
     * @return list<string> Object keys
     */
    public function unresolved(string $direction, Connection $connection): array
    {
        return array_map('strval', $connection->fetchFirstColumn(
            'SELECT object_key FROM file WHERE storage = :storage ORDER BY object_key',
            ['storage' => $direction === self::TO_OBJECT_STORAGE ? self::LOCAL_KEY : self::OBJECT_KEY],
        ));
    }

    /** @return list<string> Paths of the files of the storage, in a stable order. */
    private function paths(FilesystemOperator $storage): array
    {
        $paths = [];
        foreach ($storage->listContents('', true) as $entry) {
            if ($this->isUserFile($entry)) {
                $paths[] = $entry->path();
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    private function isUserFile(StorageAttributes $entry): bool
    {
        return $entry->isFile() && preg_match(self::IGNORED, $entry->path()) !== 1;
    }

    /**
     * Points the file records to the storage that now holds the file. The
     * URL of a file does not change: it is the application URL.
     *
     * @param array{direction: string, execute: bool, delete_source: bool, limit: int} $options
     */
    private function relocate(string $area, string $path, string $status, array $options, Connection $connection): int
    {
        $proven = in_array($status, [FileCopier::COPIED, FileCopier::VERIFIED], true);
        if ($area !== 'uploads' || !$options['execute'] || !$proven) {
            return 0;
        }

        $toObjectStorage = $options['direction'] === self::TO_OBJECT_STORAGE;

        return (int) $connection->executeStatement(
            'UPDATE file SET storage = :target WHERE storage = :source AND object_key IN (:keys)',
            [
                'target' => $toObjectStorage ? self::OBJECT_KEY : self::LOCAL_KEY,
                'source' => $toObjectStorage ? self::LOCAL_KEY : self::OBJECT_KEY,
                'keys' => [$path, '/' . $path],
            ],
            ['keys' => ArrayParameterType::STRING],
        );
    }

    /**
     * @param array{direction: string, execute: bool, delete_source: bool, limit: int} $options
     */
    private function release(FilesystemOperator $source, string $path, string $status, array $options): bool
    {
        $proven = in_array($status, [FileCopier::COPIED, FileCopier::VERIFIED], true);
        if (!$options['execute'] || !$options['delete_source'] || !$proven) {
            return false;
        }

        $source->delete($path);

        return true;
    }

    private function local(string $area): FilesystemOperator
    {
        $directory = match ($area) {
            'uploads' => $this->directories['uploads'],
            'private-uploads' => $this->directories['private_uploads'],
            default => $this->directories['private_embeddings'],
        };

        return new Filesystem(
            new LocalFilesystemAdapter($directory, null, LOCK_EX, LocalFilesystemAdapter::SKIP_LINKS),
        );
    }

    private function remote(string $area): FilesystemOperator
    {
        $prefix = match ($area) {
            'uploads' => ObjectStorageConfiguration::PREFIX_UPLOADS,
            'private-uploads' => ObjectStorageConfiguration::PREFIX_PRIVATE_UPLOADS,
            default => ObjectStorageConfiguration::PREFIX_PRIVATE_EMBEDDINGS,
        };

        return new Filesystem($this->objectStorage->adapter($this->configuration, $prefix));
    }
}
