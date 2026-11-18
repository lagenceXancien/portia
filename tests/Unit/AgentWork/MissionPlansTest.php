<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{MissionGestures, MissionPlans, MissionWaits, ToolArguments};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Lot 3 of « Processus par consigne » (14/11): the plan and log an Agent keeps, read in its folder and on waking. */
final class MissionPlansTest extends TestCase
{
    public function testThePlanIsKeptWholeWithItsLogAndReadInTheFolderAndOnWaking(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospect', $owner);
        $other = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Autre', $owner);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'm', [
            'created_by_trigger' => 'chat', 'configuration' => ['agent_label' => 'Prospects', 'gestures' => [MissionGestures::GIVE]],
            'charged_credits' => 200, 'sources' => [['type' => 'work_folder', 'id' => (string) $folder->getId()]],
        ], status: 'running');
        $plans = new MissionPlans($store);

        self::assertContains(MissionGestures::PLAN, MissionGestures::names($mission, ['work_folder']));
        $first = ['steps' => [['label' => 'Qualifier', 'status' => 'doing'], ['label' => 'Devis', 'status' => 'todo']], 'log' => 'Je commence par qualifier.'];
        ToolArguments::validate($first, MissionPlans::tool()['parameters']);
        self::assertSame(['saved' => true, 'done' => 0, 'steps' => 2], $plans->keep($mission, $first, $folder));
        self::assertSame(['saved' => true, 'done' => 1, 'steps' => 2], $plans->keep($mission, [
            'steps' => [['label' => 'Qualifier', 'status' => 'done', 'note' => 'Budget confirmé'], ['label' => 'Devis', 'status' => 'waiting']],
            'log' => 'Qualifié ; devis soumis à validation.',
        ], $folder));

        $shown = $plans->ofFolder($folder);
        self::assertCount(1, $shown, 'one plan per work, rewritten');
        self::assertSame('Prospects', $shown[0]['agent']);
        self::assertSame(['done', 'waiting'], array_column($shown[0]['steps'], 'status'));
        self::assertSame(['Qualifié ; devis soumis à validation.', 'Je commence par qualifier.'], array_column($shown[0]['log'], 'text'), 'latest first');
        self::assertSame([], $plans->ofFolder($other));

        $summary = $plans->summary((string) $mission['id'], $mission['workspace_id']);
        self::assertStringContainsString('- [fait] Qualifier (Budget confirmé)', $summary);
        self::assertStringContainsString('- [en attente] Devis', $summary);
        self::assertStringContainsString('- Qualifié ; devis soumis à validation.', $summary);
        self::assertSame('', $plans->summary('none', $mission['workspace_id']));

        // A second work of the same Agent on the folder (the next chat message): one card, the latest (14/11).
        $next = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'm2', ['charged_credits' => 80] + $mission['payload'], status: 'running');
        sleep(1);
        $plans->keep($next, ['steps' => [['label' => 'Relancer', 'status' => 'waiting']], 'log' => 'Mail parti, relance à 7 jours.'], $folder);
        $cards = $plans->ofFolder($folder);
        self::assertCount(1, $cards);
        self::assertSame((string) $next['id'], $cards[0]['mission_id']);
        // Its credits: the last work against its cap, and what all its works cost on the folder.
        // A work on the folder that wrote no plan counts too.
        $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'm3', ['charged_credits' => 50] + $mission['payload'], status: 'succeeded');
        self::assertEquals(['used' => 80, 'cap' => MissionWaits::RUN_BUDGET, 'total' => 330], $plans->ofFolder($folder)[0]['credits']);
    }
}
