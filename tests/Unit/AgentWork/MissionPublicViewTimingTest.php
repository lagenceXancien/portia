<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionService;
use PHPUnit\Framework\TestCase;

final class MissionPublicViewTimingTest extends TestCase
{
    public function testPublicViewExposesAttemptTimingAndServerClock(): void
    {
        $now = time();
        $mission = [
            'id' => 'mis-timing-1',
            'status' => 'running',
            'revision' => 2,
            'created_at' => $now - 3600,
            'owner_id' => 'user-1',
            'payload' => [
                'attempt_started_at' => $now - 45,
                'waited_seconds' => 15,
                'observed_credits' => 0,
                'charged_credits' => null,
                'collaborators' => [],
                'configuration' => [],
            ],
        ];

        $view = MissionService::publicView($mission, 'user-1');

        self::assertSame($now - 45, $view['attempt_started_at']);
        self::assertSame(15, $view['waited_seconds']);
        self::assertIsInt($view['server_now']);
        self::assertGreaterThanOrEqual($now, $view['server_now']);
        self::assertLessThanOrEqual($now + 2, $view['server_now']);
    }
}
