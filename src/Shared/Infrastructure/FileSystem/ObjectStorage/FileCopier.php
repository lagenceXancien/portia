<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Throwable;

/**
 * Copies one file from a storage to another and proves the copy (US-074):
 * same size, same SHA-256. It never overwrites a different file, and it can
 * be run again at any time: a file already copied is only verified.
 */
final class FileCopier
{
    public const COPIED = 'copied';
    public const VERIFIED = 'verified';
    public const PLANNED = 'planned';
    public const CONFLICT = 'conflict';
    public const FAILED = 'failed';

    /**
     * @return array{status: string, size: int, sha256: string, mime_type: string, detail: string}
     */
    public function copy(FilesystemOperator $source, FilesystemOperator $target, string $path, bool $execute): array
    {
        try {
            $entry = $this->describe($source, $path);

            return $entry + $this->transfer($source, $target, $path, $entry['sha256'], $execute);
        } catch (Throwable $exception) {
            return [
                'status' => self::FAILED,
                'size' => 0,
                'sha256' => '',
                'mime_type' => '',
                'detail' => substr($exception->getMessage(), 0, 200),
            ];
        }
    }

    /** @return array{status: string, detail: string} */
    private function transfer(
        FilesystemOperator $source,
        FilesystemOperator $target,
        string $path,
        string $checksum,
        bool $execute,
    ): array {
        if ($target->fileExists($path)) {
            return $this->checksum($target, $path) === $checksum
                ? ['status' => self::VERIFIED, 'detail' => 'already in the target, same content']
                : ['status' => self::CONFLICT, 'detail' => 'a different file exists in the target'];
        }

        if (!$execute) {
            return ['status' => self::PLANNED, 'detail' => 'to copy'];
        }

        $target->writeStream($path, $source->readStream($path));
        if ($this->checksum($target, $path) !== $checksum) {
            $target->delete($path);

            throw new RuntimeException('The copy differs from the source: it was removed.');
        }

        return ['status' => self::COPIED, 'detail' => 'copied and read back'];
    }

    /** @return array{size: int, sha256: string, mime_type: string} */
    private function describe(FilesystemOperator $storage, string $path): array
    {
        return [
            'size' => $storage->fileSize($path),
            'sha256' => $this->checksum($storage, $path),
            'mime_type' => $this->mimeType($storage, $path),
        ];
    }

    private function mimeType(FilesystemOperator $storage, string $path): string
    {
        try {
            return $storage->mimeType($path);
        } catch (Throwable) {
            return 'application/octet-stream';
        }
    }

    private function checksum(FilesystemOperator $storage, string $path): string
    {
        $stream = $storage->readStream($path);
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        return hash_final($context);
    }
}
