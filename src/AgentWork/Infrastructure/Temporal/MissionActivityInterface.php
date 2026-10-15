<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Temporal;
#[\Temporal\Activity\ActivityInterface(prefix: 'Avatawork.Missions.')]
interface MissionActivityInterface
{
    #[\Temporal\Activity\ActivityMethod]
    public function tick(string $runId): bool;

    /** One pass, then how long to wait before the next one; 0 when the job is over. */
    #[\Temporal\Activity\ActivityMethod]
    public function pace(string $runId, int $pollSeconds): int;
}
