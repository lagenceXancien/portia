<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

use Generator;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
use Shared\Infrastructure\Temporal\TemporalWorkflowRuntime;

final class TemporalProbeWorkflow implements TemporalProbeWorkflowInterface
{
    /**
     * The SDK returns a dynamic ActivityProxy instead of an object that
     * implements the annotated PHP interface at runtime.
     */
    private object $activities;
    private TemporalWorkflowRuntime $runtime;

    public function __construct(
        ?TemporalWorkflowRuntime $runtime = null,
        ?object $activities = null,
    ) {
        $this->runtime = $runtime ?? new TemporalWorkflowRuntime();
        $retry = RetryOptions::new()
            ->withInitialInterval('1 second')
            ->withBackoffCoefficient(2.0)
            ->withMaximumInterval('4 seconds')
            ->withMaximumAttempts(3);

        $this->activities = $activities ?? $this->runtime->activityStub(
            TemporalProbeActivityInterface::class,
            ActivityOptions::new()
                ->withScheduleToCloseTimeout('30 seconds')
                ->withStartToCloseTimeout('10 seconds')
                ->withRetryOptions($retry),
        );
    }

    public function run(TemporalProbeInput $input): Generator
    {
        if ($input->timerSeconds > 0) {
            yield $this->runtime->timer($input->timerSeconds);
        }

        return yield $this->activities->ping($input);
    }
}
