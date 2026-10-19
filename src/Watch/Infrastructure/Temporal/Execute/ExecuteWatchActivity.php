<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Closure;
use Throwable;
use Watch\Application\Services\WatchWorkerHeartbeatService;
use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Domain\Observability\WatchTraceOutcome;
use Watch\Infrastructure\Observability\NullWatchTelemetry;

final class ExecuteWatchActivity implements ExecuteWatchActivityInterface
{
    private WatchTelemetryInterface $telemetry;

    public function __construct(
        private WatchPipelineStageExecutorInterface $executor,
        ?WatchTelemetryInterface $telemetry = null,
        private ?WatchWorkerHeartbeatService $heartbeat = null,
        private ?Closure $temporalHeartbeat = null,
    ) {
        $this->telemetry = $telemetry ?? new NullWatchTelemetry();
    }

    public function execute(
        string $stage,
        WatchStageState $state,
    ): WatchStageState {
        if ($state->hasCompleted($stage)) {
            return $state;
        }
        $this->heartbeat($stage, $state);
        $started = (int) floor(microtime(true) * 1_000_000_000);
        $context = [
            'stage' => $stage,
            'watch_id' => $state->watchId,
            'run_id' => $state->runId,
        ];
        try {
            $result = $this->executor->execute($stage, $state);
            $ended = (int) floor(microtime(true) * 1_000_000_000);
            $attributes = $context + ['status' => 'ok'];
            $this->telemetry->trace(
                'activity',
                $started,
                $ended,
                $attributes,
            );
            $this->telemetry->counter(
                'activity.completed',
                1,
                $attributes,
            );

            return $result;
        } catch (Throwable $error) {
            $ended = (int) floor(microtime(true) * 1_000_000_000);
            $attributes = $context + [
                'status' => 'error',
                'error_code' => $error::class,
            ];
            $this->telemetry->trace(
                'activity',
                $started,
                $ended,
                $attributes,
                WatchTraceOutcome::FAILURE,
            );
            $this->telemetry->counter(
                'activity.failed',
                1,
                $attributes,
            );
            throw $error;
        }
    }

    private function heartbeat(
        string $stage,
        WatchStageState $state,
    ): void {
        if ($this->temporalHeartbeat !== null) {
            ($this->temporalHeartbeat)([
                'run_id' => $state->runId,
                'stage' => $stage,
                'idempotency_key' => hash(
                    'sha256',
                    $state->idempotencyKey . ':' . $stage,
                ),
            ]);
        }
        $this->heartbeat?->beat(
            'temporal-watch',
            (string) env('TEMPORAL_TASK_QUEUE', 'avatawork-watch-v1'),
            'healthy',
            ['stage' => $stage],
        );
    }
}
