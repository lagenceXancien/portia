<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

final readonly class DiscoveredSource
{
    public function __construct(
        public string $url,
        public ?string $title = null,
        public ?string $snippet = null,
        public int $rank = 0,
    ) {
    }
}
