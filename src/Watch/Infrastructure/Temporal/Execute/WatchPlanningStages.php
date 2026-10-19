<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class WatchPlanningStages
{
    public function __construct(
        private WatchPlanStage $plan,
        private WatchDiscoverStage $discover,
        private WatchCollectStage $collect,
    ) {
    }

    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState {
        return match ($stage) {
            WatchPipelineStage::PLAN => $this->plan->execute($state),
            WatchPipelineStage::DISCOVER => $this->discover->execute($state),
            WatchPipelineStage::COLLECT => $this->collect->execute($state),
            default => throw new RuntimeException('Unknown Watch planning stage.'),
        };
    }
}
