<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class FailClosedWatchStageExecutor implements WatchPipelineStageExecutorInterface
{
    public function execute(string $stage, WatchStageState $state): WatchStageState
    {
        throw new RuntimeException('Watch pipeline stage executor is not configured.');
    }
}
