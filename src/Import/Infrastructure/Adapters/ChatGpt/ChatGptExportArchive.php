<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use ZipArchive;

/**
 * Packs the importable conversations of a plan into one ZIP archive, the
 * shape the import job and its adapter work with: one directory per
 * conversation with its JSON file and the attachments present in the
 * export. The archive is kept in the private storage of the application.
 */
final class ChatGptExportArchive
{
    public function __construct(private PrivateStorageInterface $storage, private SafeFileRemover $files)
    {
    }

    /** @return FileEntity The archive, written in the private storage; not persisted yet. */
    public function store(ChatGptImportPlan $plan): FileEntity
    {
        $archivePath = $this->write($plan);
        try {
            $key = sprintf(
                'imports/chatgpt/%s/%s.zip',
                $plan->workspace->getId()->getValue()->toString(),
                bin2hex(random_bytes(12)),
            );
            $stream = fopen($archivePath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('The import archive cannot be read: ' . $archivePath);
            }
            $this->storage->writeStream($key, $stream);
            $size = (int) filesize($archivePath);
        } finally {
            $this->files->removeFile($archivePath, FileRemovalPurpose::TEMPORARY);
        }

        return new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($key),
            new Url(),
            new Size($size),
        );
    }

    /** @return string Path of the archive written in the application temporary directory; the caller removes it. */
    public function write(ChatGptImportPlan $plan): string
    {
        $path = $this->files->temporaryFile('chatgpt-');
        if ($path === false) {
            throw new RuntimeException('The import archive cannot be created.');
        }
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The import archive cannot be opened for writing: ' . $path);
        }
        foreach ($plan->importable() as $index => $row) {
            $folder = sprintf('%04d-%s', $index + 1, $this->slug(pathinfo($row->path, PATHINFO_FILENAME)));
            $archive->addFile($row->path, $folder . '/' . basename($row->path));
            foreach ($row->localFiles as $relative) {
                $archive->addFile(dirname($row->path) . '/' . $relative, $folder . '/' . $relative);
            }
        }
        $archive->close();

        return $path;
    }

    private function slug(string $name): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));

        return $slug !== '' ? mb_substr($slug, 0, 60) : 'conversation';
    }
}
