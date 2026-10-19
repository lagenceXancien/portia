<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

final readonly class WatchProviderUsage
{
    public function __construct(
        public string $provider,
        public string $operation,
        public int $requests,
        public int $credits,
        public int $durationMs,
    ) {
    }
}
