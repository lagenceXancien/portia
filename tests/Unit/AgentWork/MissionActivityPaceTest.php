<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionRunner;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\Temporal\MissionActivity;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessRuns;
use Shared\Infrastructure\I18n\LocaleTranslator;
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

    /** 30/12: the process waited for the minute's pass after each Agent. Its trouble is never the work's. */
    public function testTheProcessOfAFinishedWorkGoesOnAtOnce(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new \Doctrine\DBAL\Schema\Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'space', 'person', 'work', [], null, 'succeeded');
        $run = $store->create('run', 'space', 'person', 'work-run', [], $mission['id'], 'done');
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        // The run is over: the runner says so from its record alone.
        $runner = (new \ReflectionClass(MissionRunner::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($runner, 'store'))->setValue($runner, $store);
        $processes = $this->createMock(ProcessRuns::class);
        $processes->expects(self::once())->method('missionEnded')
            ->with(self::callback(static fn (array $ended): bool => $ended['id'] === $mission['id']))
            ->willThrowException(new \RuntimeException('process_trouble'));
        $locales = $this->createMock(LocaleTranslator::class);
        $locales->method('within')->willReturnCallback(static fn (?string $locale, callable $work): mixed => $work());

        $log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            self::assertSame(0, (new MissionActivity($runner, $em, $store, $processes, $locales))->pace($run['id'], 5));
        } finally {
            ini_set('error_log', (string) $log);
        }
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
