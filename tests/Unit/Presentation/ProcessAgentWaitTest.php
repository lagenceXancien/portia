<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\MissionWaits;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Title;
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
    /** Recette 11/12: asked « is the brief complete? », the person had no way to read what the Agent had found. */
    public function testTheTaskThatFollowsAnAgentStepCarriesItsReport(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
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
        $store->create('artifact', $ws, (string) $owner->getId(), 'm:text:1', ['document_id' => 'answer', 'sha256' => 'x'], $mission['id'], 'done');
        $store->create('artifact', $ws, (string) $owner->getId(), 'm:render:1', ['document_id' => 'file', 'file_id' => 'f', 'path' => 'a.pdf'], $mission['id'], 'done');
        $run = ['workspace_id' => $ws, 'payload' => [
            'steps' => ['t1' => ['task_id' => 'task'], 'a1' => ['mission_id' => $mission['id']], 'if1' => ['result' => 'yes']],
            'history' => [['node' => 't1', 'port' => 'next'], ['node' => 'a1', 'port' => 'blocked'], ['node' => 'a1', 'port' => 'next'], ['node' => 'if1', 'port' => 'yes']],
        ]];

        self::assertSame(['process_report_id' => 'answer'], $steps->reportBefore($run), 'its written answer, not the file it rendered');

        // Audit 22/12: whoever rereads, sends or checks sees every document so far, the latest first, deleted ones aside.
        $library = $this->createMock(LibraryItemRepositoryInterface::class);
        $library->method('ofId')->willReturnCallback(function (object $id): DocumentEntity {
            if ((string) $id->getValue() === '00000000-0000-0000-0000-00000000000f') {
                throw new \Ai\Domain\Exceptions\LibraryItemNotFoundException($id);
            }
            $document = $this->createMock(DocumentEntity::class);
            $document->method('getTitle')->willReturn(new Title('Devis ' . substr((string) $id->getValue(), -1)));

            return $document;
        });
        (new \ReflectionProperty($steps, 'documents'))->setValue($steps, $library);
        $made = $run;
        $made['payload']['history'] = [['node' => 'd1'], ['node' => 'd2'], ['node' => 'gone'], ['node' => 'd1']];
        foreach (['d1' => '1', 'd2' => '2', 'gone' => 'f'] as $one => $last) {
            $made['payload']['steps'][$one] = ['document_id' => '00000000-0000-0000-0000-00000000000' . $last];
        }
        self::assertSame(['Devis 1', 'Devis 2'], array_column($steps->documentsSoFar($made), 'title'));

        $run['payload']['steps']['t2'] = ['task_id' => 'later'];
        $run['payload']['history'][] = ['node' => 't2', 'port' => 'next'];
        self::assertSame([], $steps->reportBefore($run), 'a person has acted since: the report is no longer the news');
    }
}
