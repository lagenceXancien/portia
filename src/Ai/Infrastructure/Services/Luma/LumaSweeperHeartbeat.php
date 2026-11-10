<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Easy\Container\Attributes\Inject;
use JsonException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Throwable;

/**
 * The witness of the last successful sweep of the Luma inputs. With object
 * storage it lives in the bucket, next to the inputs it sweeps, so every
 * instance reads the witness of the one instance that runs the tasks
 * (C2-20). With local storage it stays a file of the private directory.
 */
final class LumaSweeperHeartbeat
{
    private const FILE = 'luma-input-sweeper-heartbeat.json';

    /** Under the storage-probe prefix: never public, never a site asset. */
    private const OBJECT = '.storage-check/' . self::FILE;

    public function __construct(
        #[Inject('config.dirs.private')]
        private string $privateDir,
        private ?CdnInterface $cdn = null,
        private ?ObjectStorageConfiguration $storage = null,
    ) {
    }

    public function recordSuccess(int $deleted, ?int $now = null): bool
    {
        try {
            $encoded = json_encode(
                [
                    'status' => 'success',
                    'completed_at' => $now ?? time(),
                    'deleted' => $deleted,
                ],
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return false;
        }

        if ($this->sharedStorage() !== null) {
            try {
                $this->sharedStorage()->write(self::OBJECT, $encoded);

                return true;
            } catch (Throwable) {
                return false;
            }
        }

        return is_dir($this->privateDir)
            && is_writable($this->privateDir)
            && file_put_contents($this->path(), $encoded, LOCK_EX) !== false;
    }

    public function isFresh(int $maxStaleness, ?int $now = null): bool
    {
        if ($maxStaleness < 60 || $maxStaleness > 86_400) {
            return false;
        }

        $payload = $this->payload();
        if (!is_string($payload)) {
            return false;
        }

        try {
            $data = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (!is_array($data)) {
            return false;
        }

        $completedAt = $data['completed_at'] ?? null;
        if (
            ($data['status'] ?? null) !== 'success'
            || !is_int($completedAt)
        ) {
            return false;
        }

        $now ??= time();

        return $completedAt <= $now + 60
            && $completedAt >= $now - $maxStaleness;
    }

    private function payload(): ?string
    {
        $shared = $this->sharedStorage();
        if ($shared !== null) {
            try {
                return $shared->fileExists(self::OBJECT) ? substr($shared->read(self::OBJECT), 0, 4_096) : null;
            } catch (Throwable) {
                return null;
            }
        }

        $payload = @file_get_contents($this->path(), false, null, 0, 4_096);

        return is_string($payload) ? $payload : null;
    }

    /** The bucket, when the application files live there; null with the local driver. */
    private function sharedStorage(): ?CdnInterface
    {
        return $this->storage !== null && $this->storage->usesObjectStorage() ? $this->cdn : null;
    }

    private function path(): string
    {
        return $this->privateDir . '/' . self::FILE;
    }
}
