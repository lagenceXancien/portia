<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\Services\FolderProgress;
use Presentation\Services\ProcessRuns;

/** Lot 4 of the redesign (09/11): where each folder of the list stands. */
class FolderProgressTest extends TestCase
{
    public function testARunsProgressCountsItsStepsNotItsMarks(): void
    {
        $run = [
            'id' => 'r1',
            'status' => 'active',
            'payload' => [
                'name' => 'Nouveau prospect',
                'answers' => [['label' => 'Client', 'type' => 'text', 'value' => 'Café Aurore']],
                'nodes' => [
                    ['id' => 'start', 'type' => 'start', 'label' => ''],
                    ['id' => 'qualify', 'type' => 'task', 'label' => 'Qualifier'],
                    ['id' => 'skip', 'type' => 'task', 'label' => 'Passée'],
                    ['id' => 'mark', 'type' => 'milestone', 'label' => 'Cap'],
                    ['id' => 'write', 'type' => 'task', 'label' => 'Écrire pour {Client}'],
                    ['id' => 'check', 'type' => 'approval', 'label' => 'Valider'],
                    ['id' => 'end', 'type' => 'end', 'label' => ''],
                ],
                'steps' => [
                    'start' => ['status' => 'done'],
                    'qualify' => ['status' => 'done'],
                    'skip' => ['status' => 'skipped'],
                    'mark' => ['status' => 'done'],
                    'write' => ['status' => 'active'],
                ],
            ],
        ];

        self::assertSame(
            ['id' => 'r1', 'name' => 'Nouveau prospect', 'done' => 2, 'total' => 4, 'current' => 'Écrire pour Café Aurore', 'blocked' => false],
            FolderProgress::progress($run),
        );
    }

    public function testARunsTasksAreThoseItsStepsOpened(): void
    {
        $one = '0195f0a0-0000-7000-8000-000000000001';
        $two = '0195f0a0-0000-7000-8000-000000000002';
        $three = '0195f0a0-0000-7000-8000-000000000003';
        $run = ['payload' => ['steps' => [
            'start' => ['status' => 'done'],
            'brief' => ['status' => 'done', 'task_id' => $one],
            'review' => ['status' => 'active', 'task_ids' => [$two, $three, $two]],
            'broken' => ['status' => 'active', 'task_id' => 'not-an-id'],
        ]]];

        self::assertSame([$one, $two, $three], FolderProgress::taskIds($run));
        self::assertSame([], FolderProgress::taskIds(['payload' => []]));
    }

    public function testTheRunsUnderWayOfManyFoldersComeInOneQuery(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $store = new MissionStore($db);
        $store->create(ProcessRuns::KIND, 'ws', 'me', 'a', ['name' => 'En cours'], 'folder-a', 'active');
        $store->create(ProcessRuns::KIND, 'ws', 'me', 'b', ['name' => 'Bloqué'], 'folder-b', 'blocked');
        $store->create(ProcessRuns::KIND, 'ws', 'me', 'c', ['name' => 'Fini'], 'folder-a', 'done');
        $store->create(ProcessRuns::KIND, 'ws', 'me', 'd', ['name' => 'Ailleurs'], 'folder-c', 'active');
        $store->create(ProcessRuns::KIND, 'other', 'me', 'e', ['name' => 'Autre espace'], 'folder-a', 'active');

        $names = array_map(static fn (array $run): string => $run['payload']['name'], $store->underWay(ProcessRuns::KIND, 'ws', ['folder-a', 'folder-b']));
        sort($names);

        self::assertSame(['Bloqué', 'En cours'], $names);
        self::assertSame([], $store->underWay(ProcessRuns::KIND, 'ws', []));
    }

    /** Finishing pass (10/11): a task says « step 2 of 3 », counted as the progress counts. */
    /** 11/11: the workload: each person's open tasks, and how many of them are late. */
    public function testTheOpenTasksOfAPersonCountTheLateOnes(): void
    {
        $count = new \ReflectionMethod(FolderProgress::class, 'count');
        $userId = \Ramsey\Uuid\Uuid::uuid4();
        $row = [
            'user_id' => $userId->getBytes(), 'first_name' => 'Awa', 'last_name' => 'Koné',
            'due_at' => '2026-11-01 00:00:00',
        ];
        $figures = ['open' => 0, 'late' => 0, 'people' => []];
        $figures = $count->invoke(null, $figures, $row, '2026-11-11 00:00:00');
        $figures = $count->invoke(null, $figures, ['due_at' => null] + $row, '2026-11-11 00:00:00');

        self::assertSame(
            ['id' => $userId->toString(), 'name' => 'Awa Koné', 'total' => 2, 'late' => 1],
            $figures['people'][$userId->toString()],
        );
        self::assertSame(2, $figures['open']);
        self::assertSame(1, $figures['late']);
    }

    public function testAStepKnowsItsPlaceAmongTheRealSteps(): void
    {
        $run = ['payload' => ['nodes' => [
            ['id' => 'start', 'type' => 'start'],
            ['id' => 'a', 'type' => 'task'],
            ['id' => 'mark', 'type' => 'milestone'],
            ['id' => 'b', 'type' => 'approval'],
            ['id' => 'c', 'type' => 'task'],
            ['id' => 'end', 'type' => 'end'],
        ]]];

        $this->assertSame(['process_step' => 2, 'process_steps' => 3], FolderProgress::position($run, 'b'));
        $this->assertSame([], FolderProgress::position($run, 'mark'));
    }
}
