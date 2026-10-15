<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Infrastructure\Temporal\Execute\DefaultWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\DeterministicWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStageExecutorInterface;
use Watch\Infrastructure\Temporal\LocalWatchWorkflowLauncher;
use Watch\Infrastructure\Temporal\TemporalWatchWorkflowLauncher;
use Watch\Infrastructure\Temporal\QueuedWatchWorkflowLauncher;

final class WatchOrchestrationBindings implements WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $executor = strtolower(
            (string) env('ENVIRONMENT', 'prod'),
        ) === 'test'
            && (string) env(
                'AVATAWORK_E2E_DETERMINISTIC_WATCH',
                '0',
            ) === '1'
            ? DeterministicWatchStageExecutor::class
            : DefaultWatchStageExecutor::class;
        $launcher = match (strtolower((string) env('WATCH_ORCHESTRATOR', 'local'))) {
            'temporal' => TemporalWatchWorkflowLauncher::class,
            'queued' => QueuedWatchWorkflowLauncher::class,
            default => LocalWatchWorkflowLauncher::class,
        };
        $app
            ->set(WatchPipelineStageExecutorInterface::class, $executor)
            ->set(WatchWorkflowLauncherInterface::class, $launcher);
    }
}
