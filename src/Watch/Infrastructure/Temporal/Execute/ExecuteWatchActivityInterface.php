<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

#[ActivityInterface]
interface ExecuteWatchActivityInterface
{
    #[ActivityMethod(name: 'Avatawork.Watch.ExecuteV1.Stage')]
    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState;
}
