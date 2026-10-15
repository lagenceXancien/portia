<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Throwable;

final class LocalWatchWorkflowRunner
{
    private ExecuteWatchActivityInterface $activities;
    private ExecuteWatchResultFactory $results;

    public function __construct(
        WatchPipelineStageExecutorInterface $executor,
        ?ExecuteWatchResultFactory $results = null,
    ) {
        $this->activities = new ExecuteWatchActivity($executor);
        $this->results = $results ?? new ExecuteWatchResultFactory();
    }

    public function run(
        ExecuteWatchInput $input,
        ?WatchStageState $resume = null,
    ): ExecuteWatchResult {
        $state = $resume ?? new WatchStageState(
            $input->watchId,
            $input->runId,
            $input->idempotencyKey,
        );
        try {
            foreach (WatchPipelineStage::ORDER as $stage) {
                $state = $this->activities->execute($stage, $state);
            }
        } catch (Throwable) {
            $state = $this->activities->execute(
                WatchPipelineStage::FAIL,
                $state,
            );
        }

        return $this->results->fromState($state);
    }
}
