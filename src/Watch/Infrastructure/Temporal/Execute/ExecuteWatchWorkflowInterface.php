<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Generator;
use Temporal\Workflow\QueryMethod;
use Temporal\Workflow\SignalMethod;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

#[WorkflowInterface]
interface ExecuteWatchWorkflowInterface
{
    #[WorkflowMethod(name: 'Avatawork.Watch.ExecuteV1')]
    public function run(ExecuteWatchInput $input): Generator;

    #[SignalMethod(name: 'Avatawork.Watch.ExecuteV1.Cancel')]
    public function cancel(): void;

    #[QueryMethod(name: 'Avatawork.Watch.ExecuteV1.Progress')]
    public function progress(): ?WatchStageState;
}
