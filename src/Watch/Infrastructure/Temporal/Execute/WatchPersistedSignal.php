<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;

final readonly class WatchPersistedSignal
{
    public function __construct(
        public WatchSignalEntity $entity,
        public ?CorroboratedWatchSignal $retained,
        public ?CorroboratedWatchSignal $known = null,
    ) {
    }
}
