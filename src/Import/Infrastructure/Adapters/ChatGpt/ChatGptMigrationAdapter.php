<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use File\Domain\Entities\FileEntity;
use Generator;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\Services\MigrationAdapterInterface;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use ZipArchive;

/**
 * Import adapter for ChatGPT conversations exported by the ChatVault browser
 * extension. The import job points to a ZIP archive in the private storage
 * that holds one JSON file per conversation, with its assets/ directory next
 * to it; the archive is unpacked once in a work directory and read from
 * there, batch after batch, until the scheduled task has seen every file.
 */
final class ChatGptMigrationAdapter implements MigrationAdapterInterface
{
    public const KEY = ChatGptExportReader::SOURCE;

    private string $workDirectory;

    public function __construct(
        private PrivateStorageInterface $storage,
        private ChatGptExportReader $reader,
        private ChatGptExportFiles $files,
        private ChatGptConversationBuilder $builder,
        ?string $workDirectory = null,
    ) {
        $this->workDirectory = $workDirectory ?? sys_get_temp_dir() . '/avatawork-import-' . getmyuid();
    }

    #[Override]
    public function getName(): string
    {
        return 'ChatGPT';
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Conversations exported from ChatGPT with the ChatVault extension: '
            . 'a ZIP of one JSON file per conversation, images included.';
    }

    #[Override]
    public function supports(FileEntity $file): bool
    {
        return str_ends_with(strtolower($file->getObjectKey()->value), '.zip') && $this->count($file) > 0;
    }

    #[Override]
    public function prepare(ImportJobEntity $job): void
    {
        $directory = $this->directory($job);
        if (!is_dir($directory)) {
            $this->extract($job->getFile(), $directory);
        }
        if ($job->getTotalCount() === null) {
            $job->setTotalCount(count($this->files->under($directory)));
        }
    }

    #[Override]
    public function parse(ImportJobEntity $job, int $offset = 0, ?int $limit = null): Generator
    {
        $files = array_slice($this->files->under($this->directory($job)), $offset, $limit);
        foreach ($files as $path) {
            try {
                $source = $this->reader->read($path);
            } catch (InvalidArgumentException) {
                yield 'invalid_export';
                continue;
            }

            yield $this->builder->build($source, $job, dirname($path));
        }
    }

    #[Override]
    public function cleanup(ImportJobEntity $job): void
    {
        $this->files->removeDirectory($this->directory($job));
    }

    #[Override]
    public function count(FileEntity $file): int
    {
        $directory = $this->workDirectory . '/count-' . $file->getId()->getValue()->toString();
        try {
            $this->extract($file, $directory);

            return count($this->files->under($directory));
        } finally {
            $this->files->removeDirectory($directory);
        }
    }

    private function directory(ImportJobEntity $job): string
    {
        return $this->workDirectory . '/' . $job->getId()->getValue()->toString();
    }

    /** Unpacks the archive of the private storage into the directory, refusing entries that escape it. */
    private function extract(FileEntity $file, string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('The import work directory cannot be created: ' . $directory);
        }
        $archivePath = $directory . '.zip';
        $this->download($file, $archivePath);
        try {
            $archive = new ZipArchive();
            if ($archive->open($archivePath) !== true) {
                throw new RuntimeException('The import archive cannot be opened.');
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = (string) $archive->getNameIndex($index);
                if ($this->isUnsafe($name)) {
                    throw new RuntimeException('The import archive holds an unsafe entry: ' . $name);
                }
            }
            $archive->extractTo($directory);
            $archive->close();
        } finally {
            unlink($archivePath);
        }
    }

    private function download(FileEntity $file, string $archivePath): void
    {
        $source = $this->storage->readStream($file->getObjectKey()->value);
        $target = fopen($archivePath, 'wb');
        if ($target === false) {
            throw new RuntimeException('The import archive cannot be written: ' . $archivePath);
        }
        stream_copy_to_stream($source, $target);
        fclose($target);
        fclose($source);
    }

    /** An archive entry that would be written outside the work directory. */
    private function isUnsafe(string $name): bool
    {
        return $name === ''
            || str_starts_with($name, '/')
            || str_contains($name, '..')
            || str_contains($name, "\0");
    }
}
