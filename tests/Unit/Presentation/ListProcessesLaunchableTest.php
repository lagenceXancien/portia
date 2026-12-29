<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Processes\ListProcessesRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name as WorkspaceName;

/**
 * UX PR 5 — Scaling Chat process launch to 100+ processes:
 * GET /api/processes?launchable=1 filters to published processes the user may launch,
 * sorts by recency (last_run_at DESC) then name, supports search (q) on name + description,
 * and paginates cleanly with true total, filtered_total, and has_more.
 */
final class ListProcessesLaunchableTest extends TestCase
{
    public function testLaunchableProcessesScaleToOver100WithRecencySortSearchAndPagination(): void
    {
        $owner = new UserEntity(new Email('yves@example.com'), new FirstName('Yves'), new LastName('Sieni'));
        $member = new UserEntity(new Email('koffi@example.com'), new FirstName('Koffi'), new LastName('Mensah'));
        $workspace = new WorkspaceEntity($owner, new WorkspaceName("L'Agence X"));
        $workspace->addUser($member);
        $wsId = (string) $workspace->getId();
        $ownerId = (string) $owner->getId();
        $memberId = (string) $member->getId();

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($conn->getDatabasePlatform()) as $sql) {
            $conn->executeStatement($sql);
        }
        $store = new MissionStore($conn);
        $templates = new ProcessTemplates($store);

        $insertProcess = static function (
            string $name,
            string $description,
            string $status = 'active',
            array $launchedBy = [],
            int $updatedAt = 1000,
        ) use ($conn, $wsId, $ownerId): string {
            $id = Uuid::uuid7()->toString();
            $payload = [
                'name' => $name,
                'description' => $description,
                'nodes' => [
                    ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                    ['id' => 't1', 'type' => 'task', 'label' => 'Étape 1', 'config' => []],
                    ['id' => 't2', 'type' => 'task', 'label' => 'Étape 2', 'config' => []],
                    ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
                ],
                'edges' => [
                    ['from' => 'start', 'to' => 't1', 'port' => 'next'],
                    ['from' => 't1', 'to' => 't2', 'port' => 'next'],
                    ['from' => 't2', 'to' => 'end', 'port' => 'next'],
                ],
                'launched_by' => $launchedBy,
                'ask' => [],
                'phases' => [],
            ];
            $conn->insert('agent_work_record', [
                'id' => $id,
                'workspace_id' => $wsId,
                'owner_id' => $ownerId,
                'kind' => ProcessTemplates::KIND,
                'parent_id' => null,
                'dedup_key' => hash('sha256', $id),
                'status' => $status,
                'revision' => 1,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $updatedAt,
                'updated_at' => $updatedAt,
                'next_at' => 0,
                'lease_until' => 0,
                'lease_token' => null,
            ]);

            return $id;
        };

        // Seed 105 published launchable processes (proving 100+ scale!).
        $recentIds = [];
        for ($i = 1; $i <= 102; $i++) {
            $insertProcess(sprintf('Procédure standard %03d', $i), "Description générique {$i}", 'active', [], 1000 + $i);
        }
        $recentIds['prospect'] = $insertProcess('Introduction d’un nouveau prospect', 'Qualification commerciale complète', 'active', [], 900);
        $recentIds['onboarding'] = $insertProcess('Onboarding client', 'Démarrage et ouverture du dossier', 'active', [], 910);
        $recentIds['facture'] = $insertProcess('Validation facture', 'Contrôle comptable mensuel', 'active', [], 920);

        // Seed 1 draft and 1 process restricted strictly to owner (member MUST NOT see either when launchable=1!).
        $insertProcess('Brouillon interne', 'Pas encore publié', ProcessTemplates::DRAFT, [], 2000);
        $insertProcess('Direction uniquement', 'Réservé au fondateur', 'active', [['type' => 'user', 'id' => $ownerId]], 2001);

        // Seed runs so 'prospect' (t=5000), 'onboarding' (t=4000), 'facture' (t=3000) are the 3 most recently launched!
        $seedRun = static function (string $procId, int $startedAt) use ($conn, $wsId, $memberId): void {
            $id = Uuid::uuid7()->toString();
            $conn->insert('agent_work_record', [
                'id' => $id,
                'workspace_id' => $wsId,
                'owner_id' => $memberId,
                'kind' => ProcessRuns::KIND,
                'parent_id' => 'folder-1',
                'dedup_key' => hash('sha256', $id),
                'status' => 'done',
                'revision' => 1,
                'payload' => json_encode(['process_id' => $procId, 'started_at' => $startedAt, 'steps' => []], JSON_THROW_ON_ERROR),
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
                'next_at' => 0,
                'lease_until' => 0,
                'lease_token' => null,
            ]);
        };
        $seedRun($recentIds['facture'], 3000);
        $seedRun($recentIds['onboarding'], 4000);
        $seedRun($recentIds['prospect'], 5000);

        $foldersRepo = $this->createMock(WorkFolderRepositoryInterface::class);
        $foldersRepo->method('filterByWorkspace')->willReturn($foldersRepo);
        $foldersRepo->method('filterByType')->willReturn($foldersRepo);
        $foldersRepo->method('filterNotTrashed')->willReturn($foldersRepo);
        $foldersRepo->method('getIterator')->willReturn(new \ArrayIterator([]));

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
        $agents = (new \ReflectionClass(AgentDefinitions::class))->newInstanceWithoutConstructor();

        $handler = new ListProcessesRequestHandler($templates, $audience, $foldersRepo, $runsSvc, $agents);

        $call = function (array $query = [], ?UserEntity $as = null) use ($handler, $workspace, $member): array {
            $req = $this->createMock(ServerRequestInterface::class);
            $req->method('getAttribute')->willReturnMap([
                [WorkspaceEntity::class, null, $workspace],
                [UserEntity::class, null, $as ?? $member],
            ]);
            $req->method('getQueryParams')->willReturn($query);
            $res = $handler->handle($req);

            return json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);
        };

        // 1. launchable=1 as member: excludes draft + owner-only process -> 105 launchable, sorted by recency first!
        $page1 = $call(['launchable' => '1', 'limit' => '30', 'offset' => '0']);
        self::assertSame(105, $page1['total'] ?? null);
        self::assertSame(105, $page1['filtered_total'] ?? null);
        self::assertTrue($page1['has_more'] ?? false);
        self::assertCount(30, $page1['data']);
        self::assertSame(
            ['Introduction d’un nouveau prospect', 'Onboarding client', 'Validation facture'],
            array_slice(array_column($page1['data'], 'name'), 0, 3),
        );
        self::assertSame(2, $page1['data'][0]['step_count'] ?? null);

        // 2. Search q matches both name and description case-insensitively!
        $byName = $call(['launchable' => '1', 'q' => 'onboarding']);
        self::assertSame(1, $byName['filtered_total'] ?? null);
        self::assertFalse($byName['has_more'] ?? true);
        self::assertSame(['Onboarding client'], array_column($byName['data'], 'name'));

        $byDescription = $call(['launchable' => '1', 'q' => 'comptable']);
        self::assertSame(1, $byDescription['filtered_total'] ?? null);
        self::assertSame(['Validation facture'], array_column($byDescription['data'], 'name'));

        // 3. Pagination beyond offset 90 returns remaining 15 items with has_more = false.
        $lastPage = $call(['launchable' => '1', 'limit' => '30', 'offset' => '90']);
        self::assertCount(15, $lastPage['data']);
        self::assertFalse($lastPage['has_more'] ?? true);

        // The Processes page offers « Launch » on the same ones (29/12).
        $all = array_filter($call()['data'], static fn (array $process): bool => $process['launchable']);
        self::assertCount(105, $all);

        // 4. WorkflowTool explicitly directs missing launch questions to the existing ask_questions elicitation card.
        $workflowTool = new \AgentWork\Infrastructure\Chat\WorkflowTool($runsSvc, $templates);
        self::assertStringContainsString('ask_questions', $workflowTool->getDescription());
    }
}
