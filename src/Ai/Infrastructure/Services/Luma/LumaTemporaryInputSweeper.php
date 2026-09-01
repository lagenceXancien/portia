<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

final class LumaTemporaryInputSweeper
{
    public const PREFIX = 'provider-input/luma/';
    private const MAX_SCAN = 10_000;

    public function __construct(private CdnInterface $cdn)
    {
    }

    public static function temporaryPath(string $generatedPath): string
    {
        $generatedPath = ltrim(trim($generatedPath), '/');
        if (
            $generatedPath === ''
            || strlen($generatedPath) > 900
            || str_contains($generatedPath, '..')
            || str_contains($generatedPath, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $generatedPath) === 1
        ) {
            throw new RuntimeException('Invalid temporary provider input path');
        }

        return self::PREFIX . $generatedPath;
    }

    public function sweep(
        bool $execute,
        int $ttlSeconds = 86_400,
        int $maxDeletes = 200,
        ?int $now = null,
    ): LumaTemporaryInputSweepReport {
        if ($ttlSeconds < 3_600 || $ttlSeconds > 604_800) {
            throw new RuntimeException('Luma input TTL is out of bounds');
        }
        if ($maxDeletes < 1 || $maxDeletes > 1_000) {
            throw new RuntimeException('Luma sweep batch size is out of bounds');
        }

        $cutoff = ($now ?? time()) - $ttlSeconds;
        $scanned = 0;
        $candidates = 0;
        $deleted = 0;
        $attempted = 0;
        $failed = 0;
        $remaining = false;

        foreach ($this->cdn->listContents(self::PREFIX, true) as $entry) {
            $scanned++;
            if ($scanned > self::MAX_SCAN) {
                $remaining = true;
                break;
            }
            if (!$entry->isFile() || !$this->isOwnedPath($entry->path())) {
                continue;
            }

            try {
                $lastModified = $entry->lastModified();
            } catch (Throwable) {
                $failed++;
                continue;
            }
            if ($lastModified === null || $lastModified > $cutoff) {
                continue;
            }

            $candidates++;
            if (!$execute) {
                if ($candidates > $maxDeletes) {
                    $remaining = true;
                }
                continue;
            }
            if ($attempted >= $maxDeletes) {
                $remaining = true;
                continue;
            }

            $attempted++;
            try {
                $this->cdn->delete($entry->path());
                $deleted++;
            } catch (Throwable) {
                $failed++;
            }
        }

        return new LumaTemporaryInputSweepReport(
            $execute,
            $scanned,
            $candidates,
            $deleted,
            $failed,
            $remaining,
        );
    }

    private function isOwnedPath(string $path): bool
    {
        return strlen($path) <= 1_024
            && str_starts_with($path, self::PREFIX)
            && !str_contains(substr($path, strlen(self::PREFIX)), '..')
            && !str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }
}
