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
    public function testThePlanIsKeptWholeWithItsLogAndReadOnWaking(): void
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

        $kept = array_values(array_filter($store->list(MissionPlans::KIND, (string) $workspace->getId()), static fn (array $plan): bool => ($plan['payload']['folder_id'] ?? '') === (string) $folder->getId()));
        self::assertCount(1, $kept, 'one plan per work, rewritten');
        self::assertSame(['done', 'waiting'], array_column($kept[0]['payload']['steps'], 'status'));
        self::assertSame(['Je commence par qualifier.', 'Qualifié ; devis soumis à validation.'], array_column($kept[0]['payload']['log'], 'text'));

        $summary = $plans->summary((string) $mission['id'], $mission['workspace_id']);
        self::assertStringContainsString('- [fait] Qualifier (Budget confirmé)', $summary);
        self::assertStringContainsString('- [en attente] Devis', $summary);
        self::assertStringContainsString('- Qualifié ; devis soumis à validation.', $summary);
        self::assertSame('', $plans->summary('none', $mission['workspace_id']));

        // 22/11: « À faire » shows one line per Agent at work, its plan in the Chat.
        self::assertSame([[
            'mission_id' => (string) $mission['id'], 'agent' => 'Prospects', 'owner_id' => (string) $owner->getId(), 'done' => 1, 'total' => 2, 'waiting' => false,
        ]], $plans->working($folder));
        self::assertSame([], $plans->working($other));
        self::assertSame("✓ Qualifier — Budget confirmé\n⏸ Devis", MissionPlans::lines($plans->of((string) $mission['id'], $mission['workspace_id'])));

        // A process's Agent has the process's line; a finished work, none.
        $process = $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'p', [
            'created_by_trigger' => 'process', 'configuration' => ['agent_label' => 'Rédaction'],
        ], status: 'running');
        $plans->keep($process, ['steps' => [['label' => 'Écrire', 'status' => 'doing']]], $folder);
        $mission['status'] = 'succeeded';
        $store->save($mission);
        self::assertSame([], $plans->working($folder));

        // An Agent at work without a plan has its line all the same, with no count.
        $store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'n', [
            'created_by_trigger' => 'chat', 'configuration' => ['agent_label' => 'Analyste'],
            'sources' => [['type' => 'work_folder', 'id' => (string) $folder->getId()]],
        ], status: 'queued');
        $analyst = $store->byKey('mission', (string) $workspace->getId(), 'n');
        self::assertSame([['agent' => 'Analyste', 'done' => 0, 'total' => 0, 'waiting' => false]], array_map(
            static fn (array $line): array => array_intersect_key($line, ['agent' => 0, 'done' => 0, 'total' => 0, 'waiting' => 0]),
            $plans->working($folder),
        ));

        // Waiting for someone, it says so; stuck on its provider's error (« reconciliation »), it shows no more (22/11).
        $analyst['status'] = 'waiting_user';
        $analyst = $store->save($analyst);
        self::assertTrue($plans->working($folder)[0]['waiting']);
        $analyst['status'] = 'reconciliation';
        $analyst = $store->save($analyst);
        self::assertSame([], $plans->working($folder));
    }
}
