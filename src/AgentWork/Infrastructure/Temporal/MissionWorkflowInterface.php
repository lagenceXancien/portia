<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Temporal;
#[\Temporal\Workflow\WorkflowInterface]
interface MissionWorkflowInterface
{
    #[\Temporal\Workflow\WorkflowMethod(name: 'Avatawork.Missions.RunV1')]
    public function run(string $runId, int $pollSeconds): \Generator;

    /** Someone acted: the next pass is now. */
    #[\Temporal\Workflow\SignalMethod(name: 'wake')]
    public function wake(): void;
}
