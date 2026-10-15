<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use Temporal\Client\WorkflowOptions;
use Temporal\Common\IdReusePolicy;

final class TemporalWatchWorkflowOptionsFactory
{
    public function create(string $workflowId): WorkflowOptions
    {
        return (new WorkflowOptions())
            ->withWorkflowId($workflowId)
            ->withTaskQueue(WatchTemporalWorker::DEFAULT_TASK_QUEUE)
            ->withWorkflowExecutionTimeout('2 hours')
            ->withWorkflowRunTimeout('90 minutes')
            ->withWorkflowIdReusePolicy(
                IdReusePolicy::POLICY_REJECT_DUPLICATE,
            );
    }
}
