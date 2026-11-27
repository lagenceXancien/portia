<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use SplFileInfo;

/** The conversation files of an export, found under a directory in a stable order. */
final class ChatGptExportFiles
{
    public function __construct(private ChatGptExportReader $reader, private SafeFileRemover $files)
    {
    }

    /** The directory the import works in: under the application temporary directory, so that removals are allowed. */
    public function workDirectory(): string
    {
        return $this->files->temporaryDirectory() . '/chatgpt-import';
    }

    /** @return list<string> Paths of the conversation files; a file path is returned as is when it is one. */
    public function under(string $path): array
    {
        if (is_file($path)) {
            return $this->reader->supports($path) ? [$path] : [];
        }
        if (!is_dir($path)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $this->reader->supports($entry->getPathname())) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** @return list<string> Every JSON file under the path, conversations or not, so that the plan can name the others. */
    public function jsonUnder(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }
        if (!is_dir($path)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isFile() && str_ends_with(strtolower($entry->getFilename()), '.json')) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** Removes a work directory and everything under it, through the audited remover. */
    public function removeDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            $this->files->removeDirectory($directory, FileRemovalPurpose::TEMPORARY);
        }
    }

    /** Removes a file of the work directory through the audited remover. */
    public function removeFile(string $path): void
    {
        if (is_file($path)) {
            $this->files->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }
}
