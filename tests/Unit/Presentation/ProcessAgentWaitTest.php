<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\MissionWaits;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessSteps, TaskNotices};
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Lot 5 of « Processus par consigne » (14/11): a process holds its Agent step while the Agent waits. */
final class ProcessAgentWaitTest extends TestCase
{
    public function testTheStepHoldsWhileTheAgentWaitsMovesOnWhenItEndsAndStopsWhenItsWakeFailed(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospect', $owner);
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $ws = (string) $workspace->getId();
        $mission = $store->create('mission', $ws, (string) $owner->getId(), 'm', ['created_by_trigger' => 'process'], status: 'succeeded');
        $node = ['id' => 'agent', 'type' => 'agent', 'config' => ['agent_id' => 'a', 'prompt' => 'Suis le prospect.']];
        $step = ['mission_id' => $mission['id'], 'started_at' => time()];

        self::assertTrue(MissionWaits::canWait($mission));
        self::assertSame('next', $steps->outcome($node, $step, [$folder]));

        $wait = $store->create(MissionWaits::KIND, $ws, (string) $owner->getId(), 'wait:1', ['mission_id' => $mission['id']], $mission['id'], 'active');
        self::assertNull($steps->outcome($node, $step, [$folder]), 'its turn is over, not its work');

        $wait['status'] = 'done';
        $store->save($wait);
        self::assertSame('next', $steps->outcome($node, $step, [$folder]));

        $failed = $store->create(MissionWaits::KIND, $ws, (string) $owner->getId(), 'wait:2', ['mission_id' => $mission['id']], $mission['id'], 'failed');
        self::assertSame('failed', $failed['status']);
        self::assertSame('!agent_failed', $steps->outcome($node, $step, [$folder]), 'woken too late or past its cap');
    }
}
