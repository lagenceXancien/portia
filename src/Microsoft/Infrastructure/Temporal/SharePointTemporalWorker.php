<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Temporal\Worker\FeatureFlags;
use Temporal\Worker\WorkerFactoryInterface;
use Temporal\Worker\WorkerOptions;

final class SharePointTemporalWorker
{
    /** @param \Closure(): SharePointImportActivity $activity asked again for each import */
    public function __construct(private \Closure $activity, private WorkerFactoryInterface $factory)
    {
    }

    public function run(?string $queue = null): int
    {
        FeatureFlags::$workflowDeferredHandlerStart = true;
        $queue = trim((string) $queue) ?: SharePointImportWorkflowLauncher::TASK_QUEUE;
        $worker = $this->factory->newWorker($queue, WorkerOptions::new()
            ->withMaxConcurrentActivityExecutionSize(max(1, (int) env('TEMPORAL_SHAREPOINT_ACTIVITY_WORKERS', '4')))
            ->withMaxConcurrentWorkflowTaskExecutionSize(32));
        $worker->registerWorkflowTypes(SharePointImportWorkflow::class);
        $worker->registerActivity(SharePointImportActivity::class, $this->activity);
        return $this->factory->run();
    }
}
