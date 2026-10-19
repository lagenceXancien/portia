<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

final readonly class WatchDiscoveryResult
{
    /** @param list<DiscoveredSource> $sources */
    public function __construct(
        public array $sources,
        public WatchProviderUsage $usage,
    ) {
    }
}
