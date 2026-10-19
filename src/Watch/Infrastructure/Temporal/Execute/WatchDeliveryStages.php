<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class WatchDeliveryStages
{
    public function __construct(
        private WatchDecideStage $decide,
        private WatchDeliverStage $deliver,
        private WatchTerminalStage $terminal,
    ) {
    }

    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState {
        return match ($stage) {
            WatchPipelineStage::DECIDE => $this->decide->execute($state),
            WatchPipelineStage::DELIVER => $this->deliver->execute($state),
            WatchPipelineStage::CANCEL,
            WatchPipelineStage::FAIL => $this->terminal->execute($stage, $state),
            default => throw new RuntimeException(
                'Unknown Watch delivery stage.',
            ),
        };
    }
}
