<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;
use Watch\Domain\ValueObjects\WatchRunStatus;

final class WatchTerminalStage
{
    /** A run that reached one of these states is never completed twice. */
    private const TERMINAL_STATUSES = [
        WatchRunStatus::CANCELLED,
        WatchRunStatus::FAILED,
        WatchRunStatus::SUCCEEDED,
        WatchRunStatus::PARTIAL,
    ];

    public function __construct(private WatchStageContext $context)
    {
    }

    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState {
        return match ($stage) {
            WatchPipelineStage::CANCEL => $this->cancel($state),
            WatchPipelineStage::FAIL => $this->fail($state),
            default => throw new RuntimeException(
                'Unknown Watch terminal stage.',
            ),
        };
    }

    private function cancel(WatchStageState $state): WatchStageState
    {
        [, $run] = $this->context->entities($state);
        if (!in_array($run->getStatus(), self::TERMINAL_STATUSES, true)) {
            $run->complete(WatchRunStatus::CANCELLED, $state->usage);
            $this->context->flushRuns();
        }

        return $state->complete(WatchPipelineStage::CANCEL);
    }

    private function fail(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        if (!in_array($run->getStatus(), self::TERMINAL_STATUSES, true)) {
            $message = 'The watch failed after running out of retries.';
            $run->addError('workflow_failed', $message, true)
                ->complete(WatchRunStatus::FAILED, $state->usage);
            $watch->recordFailure('workflow_failed', $message);
            $this->context->flushRuns();
        }

        return $state->complete(WatchPipelineStage::FAIL, errors: [[
            'stage' => WatchPipelineStage::FAIL,
            'code' => 'workflow_failed',
            'retryable' => true,
        ]]);
    }
}
