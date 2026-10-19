<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class DefaultWatchStageExecutor implements WatchPipelineStageExecutorInterface
{
    public function __construct(
        private WatchStageContext $context,
        private WatchPlanningStages $planning,
        private WatchIntelligenceStages $intelligence,
        private WatchPersistStage $persist,
        private WatchDeliveryStages $delivery,
    ) {
    }

    public function execute(string $stage, WatchStageState $state): WatchStageState
    {
        if (
            $stage === WatchPipelineStage::CANCEL
            || $stage === WatchPipelineStage::FAIL
        ) {
            return $this->delivery->execute($stage, $state);
        }
        if (!in_array($stage, WatchPipelineStage::ORDER, true)) {
            throw new RuntimeException('Unknown watch pipeline stage.');
        }
        if ($this->context->artifactExists($state, $stage)) {
            return $this->context->restore($state, $stage);
        }
        [, $run] = $this->context->entities($state);
        $run->start()->progress($stage);
        $this->context->flushRuns();

        return match ($stage) {
            WatchPipelineStage::PLAN,
            WatchPipelineStage::DISCOVER,
            WatchPipelineStage::COLLECT
                => $this->planning->execute($stage, $state),
            WatchPipelineStage::NORMALIZE,
            WatchPipelineStage::DEDUPLICATE,
            WatchPipelineStage::ANALYZE,
            WatchPipelineStage::CORROBORATE
                => $this->intelligence->execute($stage, $state),
            WatchPipelineStage::PERSIST => $this->persist->execute($state),
            WatchPipelineStage::DECIDE,
            WatchPipelineStage::DELIVER
                => $this->delivery->execute($stage, $state),
        };
    }
}
