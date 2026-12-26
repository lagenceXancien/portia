<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Infrastructure\Temporal\MissionActivity;
use PHPUnit\Framework\TestCase;
final class MissionActivityPaceTest extends TestCase
{
    public function testAParkedJobIsPolledLessOftenThanOneThatWorks(): void
    {
        self::assertSame(5, MissionActivity::delayFor('running', 5));
        self::assertSame(10, MissionActivity::delayFor('waiting_user', 5));
        self::assertSame(10, MissionActivity::delayFor('waiting_approval', 5));
        self::assertSame(60, MissionActivity::delayFor('waiting_budget', 5));
        // Just stopped: the credits someone adds now are picked up at once (audit 22/12).
        self::assertSame(5, MissionActivity::delayFor('waiting_budget', 5, 30));
        self::assertSame(60, MissionActivity::delayFor('waiting_budget', 5, 3600));
        self::assertSame(1, MissionActivity::delayFor('queued', 0));
        // An engine that does not answer: 5 s, 10 s, 15 s… then once a minute.
        self::assertSame([5, 10, 60], array_map(
            static fn (int $missed): int => MissionActivity::delayFor('reconciliation', 5, PHP_INT_MAX, $missed),
            [1, 2, 40],
        ));
    }

    public function testATickNeverStartsOnATransactionLeftOpen(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->beginTransaction();
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $activity = (new \ReflectionClass(MissionActivity::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($activity, 'em'))->setValue($activity, $em);
        (new \ReflectionMethod($activity, 'freshConnection'))->invoke($activity);
        self::assertFalse($db->isTransactionActive());
        // The next transaction works again, savepoints included.
        $db->beginTransaction();
        $db->beginTransaction();
        $db->rollBack();
        $db->commit();
        self::assertSame('1', (string) $db->fetchOne('SELECT 1'));
    }
}
