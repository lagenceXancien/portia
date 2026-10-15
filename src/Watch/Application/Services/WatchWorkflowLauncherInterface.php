<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;

interface WatchWorkflowLauncherInterface
{
    /**
     * Returns true when the durable workflow id exists, including a completed
     * execution. Unknown provider errors must remain visible to the caller.
     */
    public function hasStarted(string $workflowId): bool;
    public function isRunning(string $workflowId): bool;
    public function start(WatchEntity $watch, WatchRunEntity $run): string;
    public function cancel(string $workflowId): void;
}
