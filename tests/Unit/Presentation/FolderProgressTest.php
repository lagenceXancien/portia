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
}
