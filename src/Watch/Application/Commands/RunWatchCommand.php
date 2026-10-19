<?php

declare(strict_types=1);

namespace Watch\Application\Commands;

use Watch\Domain\Entities\WatchEntity;

final readonly class RunWatchCommand
{
    public function __construct(
        public WatchEntity $watch,
        public string $trigger = 'manual',
        public ?string $idempotencyKey = null,
    ) {
    }
}
