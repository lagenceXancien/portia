<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

interface WatchPipelineStageExecutorInterface
{
    public function execute(string $stage, WatchStageState $state): WatchStageState;
}
