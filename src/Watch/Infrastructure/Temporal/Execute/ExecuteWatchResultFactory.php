<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

final class ExecuteWatchResultFactory
{
    public function fromState(WatchStageState $state): ExecuteWatchResult
    {
        return new ExecuteWatchResult(
            $state->watchId,
            $state->runId,
            $this->status($state),
            $state->completedStages,
            $state->counts,
            $state->usage,
            $state->errors,
        );
    }

    private function status(WatchStageState $state): string
    {
        if ($state->failed) {
            return 'failed';
        }
        if ($state->cancelled) {
            return 'cancelled';
        }

        return $state->errors === [] ? 'succeeded' : 'partial';
    }
}
