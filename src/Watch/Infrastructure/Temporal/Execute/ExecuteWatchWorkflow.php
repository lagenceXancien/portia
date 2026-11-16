<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Generator;
use LogicException;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
use Throwable;
use Shared\Infrastructure\Temporal\TemporalWorkflowRuntime;

final class ExecuteWatchWorkflow implements ExecuteWatchWorkflowInterface
{
    private ExecuteWatchActivityInterface $activities;
    private ExecuteWatchResultFactory $results;
    private ?WatchStageState $state = null;
    private bool $cancelRequested = false;

    public function __construct(
        ?ExecuteWatchActivityInterface $activities = null,
        ?ExecuteWatchResultFactory $results = null,
        ?TemporalWorkflowRuntime $runtime = null,
    ) {
        if ($activities === null) {
            $activities = ($runtime ?? new TemporalWorkflowRuntime())->activityStub(
                ExecuteWatchActivityInterface::class,
                ActivityOptions::new()
                    ->withScheduleToCloseTimeout('15 minutes')
                    ->withStartToCloseTimeout('5 minutes')
                    ->withHeartbeatTimeout('30 seconds')
                    ->withRetryOptions(
                        RetryOptions::new()
                            ->withInitialInterval('2 seconds')
                            ->withBackoffCoefficient(2.0)
                            ->withMaximumInterval('1 minute')
                            ->withMaximumAttempts(5),
                    ),
            );
        }
        if (!$activities instanceof ExecuteWatchActivityInterface) {
            throw new LogicException('Temporal activity stub is invalid.');
        }
        $this->activities = $activities;
        $this->results = $results ?? new ExecuteWatchResultFactory();
    }

    public function run(ExecuteWatchInput $input): Generator
    {
        $this->state = new WatchStageState(
            $input->watchId,
            $input->runId,
            $input->idempotencyKey,
        );

        try {
            foreach (WatchPipelineStage::ORDER as $stage) {
                $this->state = yield $this->activities->execute(
                    $stage,
                    $this->state,
                );
                if (
                    $stage !== WatchPipelineStage::DELIVER
                    && $this->wasCancelled()
                ) {
                    return yield from $this->cancelled();
                }
            }
        } catch (Throwable) {
            $this->state = yield $this->activities->execute(
                WatchPipelineStage::FAIL,
                $this->state,
            );
        }

        return $this->results->fromState($this->state);
    }

    public function cancel(): void
    {
        $this->cancelRequested = true;
    }

    public function progress(): ?WatchStageState
    {
        return $this->state;
    }

    private function cancelled(): Generator
    {
        $this->state = yield $this->activities->execute(
            WatchPipelineStage::CANCEL,
            $this->state,
        );

        return $this->results->fromState($this->state);
    }

    private function wasCancelled(): bool
    {
        return $this->cancelRequested;
    }
}
