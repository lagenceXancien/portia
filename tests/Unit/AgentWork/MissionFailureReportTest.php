<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ClaudeMissionRunner, ConnectionGrants, MissionAccess, MissionArtifacts, MissionAttempts, MissionBillingInterface, MissionInputs, MissionMembership, MissionRunner, MissionService, MissionToolRegistryInterface, MissionTools, OperationGateway};
use AgentWork\Application\Provider\ProviderRegistry;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, Outbox, Resources, SessionConfiguration as ClaudeSessionConfiguration, SessionProvider as ClaudeSessionProvider};
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration as OpenAiSessionConfiguration, SessionProvider as OpenAiSessionProvider};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessRuns, ProcessSteps, ProcessTemplates, TaskNotices};
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Fix #1: an Agent that cannot complete its work declares failure or blockage explicitly with a reason;
 * the mission finishes failed (never succeeded), the process step enters « Agent failed » and takes « si échec ».
 */
final class MissionFailureReportTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $owner;
    private WorkspaceEntity $workspace;
    private WorkFolderEntity $folder;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);
        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Atelier Test', $this->owner);
    }

    public function testReportFailureToolIsOfferedValidatesInputAndReadsLatestAttemptOnly(): void
    {
        $tool = MissionTools::reportFailure();
        self::assertSame('report_failure', $tool['handler']);
        self::assertSame(['failed', 'blocked'], $tool['parameters']['properties']['status']['enum']);
        self::assertSame(MissionTools::REPORT_FAILURE_LABEL, MissionTools::label(MissionTools::REPORT_FAILURE));
        self::assertSame(MissionTools::REPORT_FAILURE_LABEL, ClaudeMissionRunner::toolLabel([], MissionTools::REPORT_FAILURE));

        $validated = MissionTools::validateFailureReport(['status' => 'blocked', 'reason' => '  Le brief est absent du dossier.  ']);
        self::assertSame(['status' => 'blocked', 'reason' => 'Le brief est absent du dossier.'], $validated);

        foreach ([['status' => 'ok', 'reason' => 'Raison'], ['status' => 'failed', 'reason' => '  ']] as $bad) {
            try {
                MissionTools::validateFailureReport($bad);
                self::fail('Expected refusal for ' . json_encode($bad));
            } catch (MissionException $e) {
                self::assertSame(422, $e->httpStatus);
            }
        }

        $ws = (string) $this->workspace->getId();
        $ownerId = (string) $this->owner->getId();
        $mission = $this->store->create('mission', $ws, $ownerId, 'm-report', ['attempt_id' => 'att-2'], status: 'running');
        $this->store->create('operation', $ws, $ownerId, 'op-old', [
            'name' => MissionTools::REPORT_FAILURE, 'attempt_id' => 'att-1',
            'result' => ['output' => json_encode(['status' => 'failed', 'reason' => 'Ancien essai'])],
        ], $mission['id'], 'done');
        self::assertNull(MissionTools::reportedFailure($this->store->all('operation', $ws, $mission['id']), 'att-2'));

        $this->store->create('operation', $ws, $ownerId, 'op-new', [
            'name' => MissionTools::REPORT_FAILURE, 'attempt_id' => 'att-2',
            'result' => ['output' => json_encode(['status' => 'blocked', 'reason' => 'Aucun brief lisible'])],
        ], $mission['id'], 'done');
        self::assertSame(
            ['status' => 'blocked', 'reason' => 'Aucun brief lisible'],
            MissionTools::reportedFailure($this->store->all('operation', $ws, $mission['id']), 'att-2'),
        );
    }

    public function testClaudeMissionEndsFailedWhenAgentReportsFailureBeforeEndTurn(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) {
            UserEntity::class => $this->owner,
            WorkspaceEntity::class => $this->workspace,
            default => null,
        });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($this->store, $em, $membership));
        $profile = new RuntimeProfile([
            'enabled' => true, 'workspace_ids' => [(string) $this->workspace->getId()], 'stage' => 'recette',
            'max_concurrent_missions' => 1, 'max_concurrent_workspace_missions' => 1, 'worker_concurrency' => 1,
            'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1,
        ]);
        $tools = $this->createMock(MissionToolRegistryInterface::class);
        $tools->method('definitions')->willReturn([]);
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_ends_with($path, '/events')) {
                return new MockResponse(json_encode(['data' => [
                    ['id' => 'idle', 'type' => 'session.status_idle', 'processed_at' => '2026-12-08T12:00:01Z', 'stop_reason' => ['type' => 'end_turn', 'event_ids' => []]],
                ], 'next_page' => null]));
            }
            if (str_ends_with($path, '/files')) {
                return new MockResponse(json_encode(['data' => [], 'has_more' => false]));
            }
            if ($path === '/v1/sessions/s_fail') {
                return new MockResponse(json_encode(['id' => 's_fail', 'status' => 'idle', 'usage' => ['list_cost' => ['amount' => '10', 'currency' => 'USD']]]));
            }
            throw new \RuntimeException('Unexpected request ' . $method . ' ' . $url);
        });
        $client = new AgentsClient($http, 'test');
        $billing = $this->createMock(MissionBillingInterface::class);
        $billing->method('settle')->willReturnCallback(static fn ($ws, $m, $cost) => min($cost, $m['payload']['credit_cap']));
        $anthropic = new ManagedAgentsClient($http, 'test');
        $provider = new ClaudeSessionProvider($anthropic);
        $registry = new ProviderRegistry(new OpenAiSessionProvider($client), $provider);
        $inputs = new MissionInputs($access, $this->createMock(FileService::class), $this->store, $client, providers: $registry);
        $config = new ClaudeSessionConfiguration($profile, new Resources($this->store, $anthropic), $anthropic, new \AgentWork\Application\MissionGatewayToken(), $inputs, $tools);
        $artifacts = new MissionArtifacts($this->store, $access, $em, $this->createMock(PrivateStorageInterface::class), $client, $registry);
        $gateway = new OperationGateway($this->store, $tools, $access, $profile);
        $claude = new ClaudeMissionRunner($this->store, $profile, $access, $anthropic, $config, $provider, new Outbox($this->store, $anthropic), $gateway, $artifacts, $billing);
        $runner = new MissionRunner($this->store, $access, $profile, $client, new OpenAiSessionConfiguration($profile, $tools), $gateway, $artifacts, $billing, $claude);

        $mission = $this->store->create('mission', (string) $this->workspace->getId(), (string) $this->owner->getId(), 'm-claude-fail', [
            'prompt' => 'Lis le brief', 'sources' => [], 'collaborators' => [], 'context_revoked' => false,
            'credit_cap' => 100, 'session_id' => 's_fail', 'created_by_trigger' => 'process', 'charged_credits' => null,
            'configuration' => ['model' => 'test', 'connections' => [], 'profile' => ['provider' => 'anthropic_managed_agents', 'credits' => ['credits_per_usd' => 10]]],
        ], status: 'running');
        $mission = (new MissionAttempts($this->store))->ensure($mission);
        $run = $this->store->create('run', $mission['workspace_id'], $mission['owner_id'], 'run-fail', [], $mission['id'], 'active');
        $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op-fail', [
            'name' => MissionTools::REPORT_FAILURE, 'attempt_id' => $mission['payload']['attempt_id'],
            'result' => ['output' => json_encode(['status' => 'failed', 'reason' => 'Le dossier ne contient aucun brief.'], JSON_UNESCAPED_UNICODE), 'credits' => 0.0],
        ], $mission['id'], 'done');

        self::assertFalse($runner->tick($run['id']));
        $m = $this->store->get($mission['id']);
        $m['payload']['claude_outputs_after'] = time() - 1;
        $this->store->save($m);
        self::assertTrue($runner->tick($run['id']));

        $finished = $this->store->get($mission['id']);
        self::assertSame('failed', $finished['status']);
        self::assertSame('agent_failed', $finished['payload']['error']);
        self::assertSame('Le dossier ne contient aucun brief.', $finished['payload']['failure_reason']);
        self::assertSame('failed', $finished['payload']['reported_status']);
        $view = MissionService::publicView($finished);
        self::assertSame('Le dossier ne contient aucun brief.', $view['failure_reason']);

        // Reopening supersedes the previous failure report so a resumed run can succeed cleanly.
        $reopened = (new MissionAttempts($this->store))->reopen($finished);
        self::assertArrayNotHasKey('failure_reason', $reopened['payload']);
        self::assertNull(MissionTools::reportedFailure($this->store->all('operation', $mission['workspace_id'], $mission['id']), $reopened['payload']['attempt_id']));
    }

    public function testProcessStepFailsAndFollowsFailureEdgeOrBlocksWithAgentReason(): void
    {
        $ws = (string) $this->workspace->getId();
        $ownerId = (string) $this->owner->getId();
        $notices = [];
        $taskNotices = $this->createMock(TaskNotices::class);
        $taskNotices->method('notice')->willReturnCallback(static function ($person, $folder, $kind, callable $line) use (&$notices): void {
            $notices[] = $line();
        });
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $taskNotices,
            $this->store,
            $this->createMock(EntityManagerInterface::class),
        );
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($this->folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($this->owner);
        $runs = new ProcessRuns(
            $this->store,
            new ProcessTemplates($this->store),
            $steps,
            $folders,
            $this->createMock(WorkFolderService::class),
            $users,
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
        );

        // Even if a mission row says succeeded, an explicit report_failure turns the step into !agent_failed.
        $mission1 = $this->store->create('mission', $ws, $ownerId, 'm-p1', ['created_by_trigger' => 'process', 'attempt_id' => 'a1'], status: 'succeeded');
        $this->store->create('operation', $ws, $ownerId, 'op-p1', [
            'name' => MissionTools::REPORT_FAILURE, 'attempt_id' => 'a1',
            'result' => ['output' => json_encode(['status' => 'blocked', 'reason' => 'Aucun brief trouvé dans le dossier.'], JSON_UNESCAPED_UNICODE)],
        ], $mission1['id'], 'done');

        // Case A: « si échec » arrow drawn -> routes along ProcessTemplates::FAILED with reason_detail.
        $runWithFallback = $this->store->create(ProcessRuns::KIND, $ws, $ownerId, 'run-fallback', [
            'process_id' => 'p1', 'name' => 'Nouveau prospect',
            'folder_id' => (string) $this->folder->getId(), 'task_folder_id' => (string) $this->folder->getId(),
            'launcher_id' => $ownerId,
            'nodes' => [
                'start' => ['id' => 'start', 'type' => 'start', 'label' => 'Début', 'config' => []],
                'read' => ['id' => 'read', 'type' => 'agent', 'label' => 'Lire le brief', 'config' => ['agent_id' => 'ag', 'prompt' => 'Lis.']],
                'ok' => ['id' => 'ok', 'type' => 'end', 'label' => 'Fin OK', 'config' => []],
                'fallback' => ['id' => 'fallback', 'type' => 'end', 'label' => 'Fin échec', 'config' => []],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'read', 'port' => 'next'],
                ['from' => 'read', 'to' => 'ok', 'port' => 'next'],
                ['from' => 'read', 'to' => 'fallback', 'port' => ProcessTemplates::FAILED],
            ],
            'steps' => ['read' => ['status' => 'active', 'started_at' => time(), 'count' => 1, 'mission_id' => $mission1['id']]],
            'history' => [], 'started_at' => time(), 'answers' => [],
        ], (string) $this->folder->getId(), 'active');

        $afterFallback = $runs->advance($runWithFallback);
        self::assertSame('done', $afterFallback['status']);
        self::assertSame(ProcessTemplates::FAILED, $afterFallback['payload']['steps']['read']['port']);
        self::assertSame('agent_failed', $afterFallback['payload']['steps']['read']['reason']);
        self::assertSame('Aucun brief trouvé dans le dossier.', $afterFallback['payload']['steps']['read']['reason_detail']);
        self::assertArrayHasKey('fallback', $afterFallback['payload']['steps']);
        self::assertArrayNotHasKey('ok', $afterFallback['payload']['steps']);

        // Case B: no « si échec » arrow -> step stops as blocked (« Agent failed ») with reason_detail and launcher notified.
        $mission2 = $this->store->create('mission', $ws, $ownerId, 'm-p2', [
            'created_by_trigger' => 'process', 'error' => 'agent_failed', 'failure_reason' => 'Accès refusé à la pièce jointe.',
        ], status: 'failed');
        $runNoFallback = $this->store->create(ProcessRuns::KIND, $ws, $ownerId, 'run-block', [
            'process_id' => 'p2', 'name' => 'Nouveau prospect',
            'folder_id' => (string) $this->folder->getId(), 'task_folder_id' => (string) $this->folder->getId(),
            'launcher_id' => $ownerId,
            'nodes' => [
                'start' => ['id' => 'start', 'type' => 'start', 'label' => 'Début', 'config' => []],
                'read' => ['id' => 'read', 'type' => 'agent', 'label' => 'Lire le brief', 'config' => ['agent_id' => 'ag', 'prompt' => 'Lis.']],
                'ok' => ['id' => 'ok', 'type' => 'end', 'label' => 'Fin OK', 'config' => []],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'read', 'port' => 'next'],
                ['from' => 'read', 'to' => 'ok', 'port' => 'next'],
            ],
            'steps' => ['read' => ['status' => 'active', 'started_at' => time(), 'count' => 1, 'mission_id' => $mission2['id']]],
            'history' => [], 'started_at' => time(), 'answers' => [],
        ], (string) $this->folder->getId(), 'active');

        $afterBlock = $runs->advance($runNoFallback);
        self::assertSame('blocked', $afterBlock['status']);
        self::assertSame('blocked', $afterBlock['payload']['steps']['read']['status']);
        self::assertSame('agent_failed', $afterBlock['payload']['steps']['read']['reason']);
        self::assertSame('Accès refusé à la pièce jointe.', $afterBlock['payload']['steps']['read']['reason_detail']);
        self::assertNotEmpty($notices);
        self::assertStringContainsString('Accès refusé à la pièce jointe.', $notices[0]);
    }
}
