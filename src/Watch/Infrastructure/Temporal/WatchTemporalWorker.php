<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use LogicException;
use Temporal\Worker\FeatureFlags;
use Temporal\Worker\WorkerFactoryInterface;
use Temporal\Worker\WorkerOptions;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeActivity;
use Watch\Infrastructure\Temporal\Probe\TemporalProbeWorkflow;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchActivity;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchWorkflow;
use Watch\Infrastructure\Temporal\Execute\FailClosedWatchStageExecutor;
use Watch\Application\Services\WatchWorkerHeartbeatService;

final class WatchTemporalWorker
{
    public const DEFAULT_TASK_QUEUE = 'avatawork-watch-v1';

    private ExecuteWatchActivity $executeActivity;

    public function __construct(
        ?ExecuteWatchActivity $executeActivity = null,
        private ?WatchWorkerHeartbeatService $heartbeat = null,
        private ?WorkerFactoryInterface $factory = null,
    ) {
        $this->executeActivity = $executeActivity
            ?? new ExecuteWatchActivity(new FailClosedWatchStageExecutor());
    }

    /** @return list<class-string> */
    public function workflowTypes(): array
    {
        return [TemporalProbeWorkflow::class, ExecuteWatchWorkflow::class];
    }

    /** @return list<object> */
    public function activityImplementations(): array
    {
        return [new TemporalProbeActivity(), $this->executeActivity];
    }

    public function run(?string $taskQueue = null): int
    {
        FeatureFlags::$workflowDeferredHandlerStart = true;
        FeatureFlags::$warnOnWorkflowUnfinishedHandlers = true;
        FeatureFlags::$cancelAbandonedChildWorkflows = true;
        FeatureFlags::$throwDestructMemorizedInstanceException = true;
        FeatureFlags::$warnOnActivityMethodWithoutAttribute = true;

        $taskQueue = trim((string) $taskQueue) ?: self::DEFAULT_TASK_QUEUE;
        $this->heartbeat?->beat('temporal-watch', $taskQueue, 'starting', ['pid' => getmypid() ?: 0]);
        $factory = $this->factory;
        if ($factory === null) {
            throw new LogicException(
                'Temporal worker factory was not configured.',
            );
        }
        $worker = $factory->newWorker(
            $taskQueue,
            WorkerOptions::new()
                ->withMaxConcurrentActivityExecutionSize(8)
                ->withMaxConcurrentWorkflowTaskExecutionSize(32),
        );

        foreach ($this->workflowTypes() as $workflowType) {
            $worker->registerWorkflowTypes($workflowType);
        }

        $worker->registerActivityImplementations(...$this->activityImplementations());
        $this->heartbeat?->beat('temporal-watch', $taskQueue, 'healthy', ['pid' => getmypid() ?: 0]);
        try {
            $result = $factory->run();
            $this->heartbeat?->beat('temporal-watch', $taskQueue, 'stopped');
            return $result;
        } catch (\Throwable $error) {
            $this->heartbeat?->beat('temporal-watch', $taskQueue, 'error', ['error_code' => $error::class]);
            throw $error;
        }
    }
}
