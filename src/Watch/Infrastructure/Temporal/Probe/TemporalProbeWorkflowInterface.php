<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

use Generator;
use Temporal\Workflow\WorkflowInterface;
use Temporal\Workflow\WorkflowMethod;

#[WorkflowInterface]
interface TemporalProbeWorkflowInterface
{
    #[WorkflowMethod(name: 'Avatawork.Watch.TemporalProbe')]
    public function run(TemporalProbeInput $input): Generator;
}
