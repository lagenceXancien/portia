<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Easy\Container\Attributes\Inject;
use JsonException;

final class LumaSweeperHeartbeat
{
    private const FILE = 'luma-input-sweeper-heartbeat.json';

    public function __construct(
        #[Inject('config.dirs.private')]
        private string $privateDir,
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

        return is_dir($this->privateDir)
            && is_writable($this->privateDir)
            && file_put_contents($this->path(), $encoded, LOCK_EX) !== false;
    }

    public function isFresh(int $maxStaleness, ?int $now = null): bool
    {
        if ($maxStaleness < 60 || $maxStaleness > 86_400) {
            return false;
        }

        $payload = @file_get_contents($this->path(), false, null, 0, 4_096);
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

    private function path(): string
    {
        return $this->privateDir . '/' . self::FILE;
    }
}
