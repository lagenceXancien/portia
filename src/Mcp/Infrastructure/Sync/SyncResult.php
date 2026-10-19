<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

/**
 * What one synchronisation changed.
 */
final class SyncResult
{
    public function __construct(
        public readonly int $added,
        public readonly int $updated,
        public readonly int $removed,
        public readonly int $unavailable,
        /** Allowed tools the server redescribed, back to "ask" (Avatawork). */
        public readonly int $reviewed = 0,
    ) {
    }

    public function total(): int
    {
        return $this->added + $this->updated;
    }
}
