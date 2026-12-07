<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Throwable;

/**
 * Storage areas the application must be able to use: local directories, or
 * the bucket when files live in an object storage (US-071). Reported as
 * booleans only: paths, bucket and endpoint never leave the process.
 */
final class StorageProbe
{
    private const PROBE = '.storage-check/readiness';

    public function __construct(
        #[Inject('config.dirs.private_uploads')]
        private string $privateUploadsPath,
        #[Inject('config.dirs.private_embeddings')]
        private string $embeddingsPath,
        #[Inject('config.dirs.cache')]
        private string $cachePath,
        #[Inject('config.dirs.uploads')]
        private string $publicUploadsPath,
        private ?ObjectStorageConfiguration $storage = null,
        private ?CdnInterface $cdn = null,
    ) {
    }

    /** @return array<string, bool> */
    public function checks(): array
    {
        if ($this->storage !== null && $this->storage->usesObjectStorage()) {
            // The three areas are prefixes of one bucket: one request answers
            // for all of them.
            $reachable = $this->reachable();

            return [
                'private_uploads' => $reachable,
                'private_embeddings' => $reachable,
                'cache' => $this->writable($this->cachePath),
                'public_uploads' => $reachable,
            ];
        }

        return [
            'private_uploads' => $this->writable($this->privateUploadsPath),
            'private_embeddings' => $this->writable($this->embeddingsPath),
            'cache' => $this->writable($this->cachePath),
            'public_uploads' => $this->writable($this->publicUploadsPath),
        ];
    }

    private function reachable(): bool
    {
        if ($this->cdn === null) {
            return false;
        }

        try {
            $this->cdn->fileExists(self::PROBE);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function writable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }
}
