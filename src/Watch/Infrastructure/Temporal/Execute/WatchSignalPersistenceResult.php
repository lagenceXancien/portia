<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;

final readonly class WatchSignalPersistenceResult
{
    /**
     * @param list<CorroboratedWatchSignal> $retained
     * @param list<array{0:CorroboratedWatchSignal,1:WatchSignalEntity}> $editable
     * @param list<CorroboratedWatchSignal> $known Every persisted signal, kept or not.
     */
    public function __construct(
        public int $count,
        public array $retained,
        public array $editable,
        public array $known = [],
    ) {
    }
}
