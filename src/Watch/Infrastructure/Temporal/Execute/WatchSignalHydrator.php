<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;

final class WatchSignalHydrator
{
    /** @param array<string,mixed> $row */
    public function hydrate(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $row,
    ): WatchPersistedSignal {
        $hydration = (new WatchSignalRowDecoder())->decode($row);
        $entity = new WatchSignalEntity(
            $watch,
            $run,
            $hydration->claim,
            $hydration->assessment,
            $hydration->evidence,
            $hydration->disposition,
        );

        return new WatchPersistedSignal(
            $entity,
            $hydration->retained(),
            $hydration->corroborated(),
        );
    }
}
