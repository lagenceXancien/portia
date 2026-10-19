<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

final readonly class WatchCollectionResult
{
    public function __construct(
        public CollectedPage $page,
        public WatchProviderUsage $usage,
    ) {
    }
}
