<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class WatchIntelligenceStages
{
    public function __construct(
        private WatchNormalizeStage $normalize,
        private WatchDeduplicateStage $deduplicate,
        private WatchAnalyzeStage $analyze,
        private WatchCorroborateStage $corroborate,
    ) {
    }

    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState {
        return match ($stage) {
            WatchPipelineStage::NORMALIZE => $this->normalize->execute($state),
            WatchPipelineStage::DEDUPLICATE => $this->deduplicate->execute($state),
            WatchPipelineStage::ANALYZE => $this->analyze->execute($state),
            WatchPipelineStage::CORROBORATE => $this->corroborate->execute($state),
            default => throw new RuntimeException('Unknown Watch intelligence stage.'),
        };
    }
}
