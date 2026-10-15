<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

final readonly class WatchConfiguration
{
    /** @param array<string,mixed> $provider */
    public function __construct(
        public ?string $topic = null,
        public int $frequencyMinutes = 1440,
        public string $timezone = 'UTC',
        public array $provider = [],
        public ?string $objective = null,
    ) {
    }
}
