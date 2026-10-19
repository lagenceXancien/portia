<?php

declare(strict_types=1);

namespace Watch\Application\Services;

final readonly class WatchDispatchOutcome
{
    public function __construct(
        public int $started = 0,
        public int $duplicates = 0,
        public int $failed = 0,
        public int $quotaBlocked = 0,
        public ?string $errorCode = null,
        public string $watchId = '',
    ) {
    }
}
