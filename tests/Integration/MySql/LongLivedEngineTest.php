<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use AgentWork\Infrastructure\Temporal\MissionActivity;
use Doctrine\ORM\EntityManagerInterface;

final class LongLivedEngineTest extends MySqlTestCase
{
    /** Real trial of 24/12: one refused writing stopped every work given to that engine until it was restarted. */
    public function testADatabaseErrorDoesNotStopAnEngineForGood(): void
    {
        $service = require dirname(__DIR__, 3) . '/bootstrap/worker.php';
        $activity = $service(MissionActivity::class);
        self::assertSame($activity, $service(MissionActivity::class), 'the same one as long as all is well');

        // What Doctrine does by itself when a writing fails, and never undoes.
        $service(EntityManagerInterface::class)->close();

        self::assertTrue($service(EntityManagerInterface::class)->isOpen());
        self::assertNotSame($activity, $service(MissionActivity::class));
    }
}
