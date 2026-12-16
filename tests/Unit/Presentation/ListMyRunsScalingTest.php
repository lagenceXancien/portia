<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentComposition;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Processes\ListMyRunsRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name as WorkspaceName;

/**
 * Scaling "Projets › En cours" to 1,000+ live runs:
 * priority sorting (blocked -> waits_for_me -> newest active), true total/counts,
 * search (q), filter (all|blocked|waiting), pagination (limit/offset/has_more),
 * and SQL status filtering so finished runs never crowd out live ones.
 */
final class ListMyRunsScalingTest extends TestCase
{
    public function testPriorityOrderTrueCountsSearchFilterPaginationAndFinishedRunsDoNotCrowdOutLiveRuns(): void
    {
        $owner = new UserEntity(new Email('yves@example.com'), new FirstName('Yves'), new LastName('Sieni'));
        $koffi = new UserEntity(new Email('koffi@example.com'), new FirstName('Koffi'), new LastName('Mensah'));
        $workspace = new WorkspaceEntity($owner, new WorkspaceName("L'Agence X"));
        $workspace->addUser($koffi);
        $wsId = (string) $workspace->getId();
        $me = (string) $owner->getId();

        $folderA = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);
        $folderB = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Atelier Baobab', $owner);
        $foldersById = [
            (string) $folderA->getId() => $folderA,
            (string) $folderB->getId() => $folderB,
        ];

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($conn->getDatabasePlatform()) as $sql) {
            $conn->executeStatement($sql);
        }
        $store = new MissionStore($conn);
        $templates = new ProcessTemplates($store);

        // Seed 20 finished runs first + 12 live runs (older blocked, middle waiting, newer active on Koffi).
        $insertRun = static function (string $key, string $name, WorkFolderEntity $folder, string $status, ?string $assignee, int $createdAt) use ($conn, $wsId, $me): void {
            $payload = [
                'process_id' => 'proc-1',
                'name' => $name,
                'folder_id' => (string) $folder->getId(),
                'task_folder_id' => (string) $folder->getId(),
                'launcher_id' => $me,
                'started_at' => $createdAt,
                'nodes' => [
                    'start' => ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                    's1' => ['id' => 's1', 'type' => 'task', 'label' => 'Étape 1', 'config' => []],
                    'end' => ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
                ],
                'edges' => [
                    ['from' => 'start', 'to' => 's1', 'port' => 'next'],
                    ['from' => 's1', 'to' => 'end', 'port' => 'next'],
                ],
                'steps' => [
                    's1' => $status === 'done'
                        ? ['status' => 'done', 'port' => 'next']
                        : ['status' => $status, 'assignee' => $assignee, 'assignees' => $assignee ? [$assignee] : []],
                ],
                'history' => [],
                'answers' => [],
                'asked' => [],
                'roles' => [],
            ];
            $conn->insert('agent_work_record', [
                'id' => \Ramsey\Uuid\Uuid::uuid7()->toString(),
                'workspace_id' => $wsId,
                'owner_id' => $me,
                'kind' => 'process_run',
                'parent_id' => (string) $folder->getId(),
                'dedup_key' => hash('sha256', $key),
                'status' => $status,
                'revision' => 1,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
                'next_at' => 0,
                'lease_until' => 0,
                'lease_token' => null,
            ]);
        };

        // 1. Oldest blocked runs (must still sort FIRST ahead of newer active runs!).
        $insertRun('b1', 'Onboarding bloqué', $folderB, 'blocked', $me, 1000);
        $insertRun('b2', 'Devis urgent', $folderA, 'blocked', $me, 1010);

        // 2. Waiting on Yves (must sort SECOND after blocked!).
        $insertRun('w1', 'Validation Baobab', $folderB, 'active', $me, 1020);
        $insertRun('w2', 'Brief Kora', $folderA, 'active', $me, 1030);
        $insertRun('w3', 'Signature client', $folderA, 'active', $me, 1040);

        // 3. 7 newer active runs assigned to Koffi (total live = 12 > old silent cap of 10!).
        for ($i = 1; $i <= 7; $i++) {
            $insertRun("a{$i}", "Campagne #{$i}", $i % 2 === 0 ? $folderB : $folderA, 'active', (string) $koffi->getId(), 2000 + $i);
        }

        // 4. 520 newer finished runs (must NEVER crowd out the 12 live runs despite MissionStore's 500-row batch size!).
        for ($i = 1; $i <= 520; $i++) {
            $insertRun("done{$i}", "Fini #{$i}", $folderA, 'done', $me, 5000 + $i);
        }

        $foldersRepo = $this->createMock(WorkFolderRepositoryInterface::class);
        $foldersRepo->method('ofId')->willReturnCallback(static fn (Id $id): WorkFolderEntity => $foldersById[(string) $id]);

        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $runsSvc = new ProcessRuns(
            $store,
            $templates,
            $steps,
            $foldersRepo,
            $this->createMock(WorkFolderService::class),
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
        );
        $audience = new AgentAudience($store);
        $handler = new ListMyRunsRequestHandler($runsSvc, $templates, $foldersRepo, $audience);

        $call = function (array $query = []) use ($handler, $workspace, $owner): array {
            $req = $this->createMock(ServerRequestInterface::class);
            $req->method('getAttribute')->willReturnMap([
                [WorkspaceEntity::class, null, $workspace],
                [UserEntity::class, null, $owner],
            ]);
            $req->method('getQueryParams')->willReturn($query);
            $res = $handler->handle($req);

            return json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);
        };

        // Default page with limit=4: blocked first (newest first: b2 then b1), then waiting (w3 then w2), true total = 12!
        $page1 = $call(['limit' => '4', 'offset' => '0']);
        self::assertSame(12, $page1['total'] ?? null);
        self::assertSame(2, $page1['blocked_count'] ?? null);
        self::assertSame(3, $page1['waiting_count'] ?? null);
        self::assertSame(12, $page1['filtered_total'] ?? null);
        self::assertTrue($page1['has_more'] ?? false);
        self::assertSame(['Devis urgent', 'Onboarding bloqué', 'Signature client', 'Brief Kora'], array_column($page1['runs'], 'name'));

        // Page 2 (offset=4, limit=4): remaining waiting (w1) then newest active (Campagne #7, #6, #5).
        $page2 = $call(['limit' => '4', 'offset' => '4']);
        self::assertTrue($page2['has_more']);
        self::assertSame(['Validation Baobab', 'Campagne #7', 'Campagne #6', 'Campagne #5'], array_column($page2['runs'], 'name'));

        // Filter = blocked: 2 runs, has_more = false.
        $blocked = $call(['filter' => 'blocked']);
        self::assertSame(2, $blocked['filtered_total']);
        self::assertFalse($blocked['has_more']);
        self::assertSame(['Devis urgent', 'Onboarding bloqué'], array_column($blocked['runs'], 'name'));

        // Filter = waiting: 3 runs.
        $waiting = $call(['filter' => 'waiting']);
        self::assertSame(3, $waiting['filtered_total']);
        self::assertSame(['Signature client', 'Brief Kora', 'Validation Baobab'], array_column($waiting['runs'], 'name'));

        // Search q matches project name ("baobab") AND process name ("urgent") case-insensitively!
        $byProject = $call(['q' => 'baobab']);
        self::assertSame(5, $byProject['filtered_total']); // b1, w1, Campagne #2, #4, #6
        self::assertSame('Onboarding bloqué', $byProject['runs'][0]['name']);

        $byProcess = $call(['q' => 'urgent']);
        self::assertSame(1, $byProcess['filtered_total']);
        self::assertSame(['Devis urgent'], array_column($byProcess['runs'], 'name'));
    }
}
