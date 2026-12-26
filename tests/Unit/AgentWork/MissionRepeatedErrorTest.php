<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ClaudeMissionRunner, ConnectionGrants, MissionAccess, MissionArtifacts, MissionAttempts, MissionBillingInterface, MissionErrorLimit, MissionInputs, MissionMembership, MissionRunner, MissionToolRegistryInterface, OperationGateway};
use AgentWork\Application\Provider\ProviderRegistry;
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
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\{WorkFolderTaskStatus, WorkFolderType};
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Fix #2: a repeated error (e.g. anthropic_http_400) stops the mission after a bounded number of tries
 * with a readable reason, and notifies both the step owner and the process launcher in My tasks.
 */
final class MissionRepeatedErrorTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $launcher;
    private UserEntity $stepOwner;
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
        [$this->launcher, $this->workspace] = Fixtures::userAndWorkspace();
        $this->stepOwner = new UserEntity(new Email('owner@example.test'), new FirstName('Koffi'), new LastName('Mensah'));
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Prospect Test', $this->launcher);
    }

    public function testClaudeMissionStopsAfterMaxRepeatedHttp400ErrorsWithReadableReason(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) {
            UserEntity::class => $this->launcher,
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
            'poll_seconds' => 5, 'max_mission_seconds' => 1800, 'trace_retention_days' => 1, 'max_repeated_errors' => 3,
        ]);
        $tools = $this->createMock(MissionToolRegistryInterface::class);
        $tools->method('definitions')->willReturn([]);

        // Every provider call returns HTTP 400 — previously looped for 25+ minutes!
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;
            return new MockResponse('{"error":{"type":"invalid_request_error","message":"bad payload"}}', ['http_code' => 400]);
        });
        $client = new AgentsClient($http, 'test');
        $billing = $this->createMock(MissionBillingInterface::class);
        $billing->method('settle')->willReturn(0.0);
        $anthropic = new ManagedAgentsClient($http, 'test');
        $provider = new ClaudeSessionProvider($anthropic);
        $registry = new ProviderRegistry(new OpenAiSessionProvider($client), $provider);
        $inputs = new MissionInputs($access, $this->createMock(FileService::class), $this->store, $client, providers: $registry);
        $config = new ClaudeSessionConfiguration($profile, new Resources($this->store, $anthropic), $anthropic, new \AgentWork\Application\MissionGatewayToken(), $inputs, $tools);
        $artifacts = new MissionArtifacts($this->store, $access, $em, $this->createMock(PrivateStorageInterface::class), $client, $registry);
        $gateway = new OperationGateway($this->store, $tools, $access, $profile);
        $claude = new ClaudeMissionRunner($this->store, $profile, $access, $anthropic, $config, $provider, new Outbox($this->store, $anthropic), $gateway, $artifacts, $billing);
        $runner = new MissionRunner($this->store, $access, $profile, $client, new OpenAiSessionConfiguration($profile, $tools), $gateway, $artifacts, $billing, $claude);

        $mission = $this->store->create('mission', (string) $this->workspace->getId(), (string) $this->launcher->getId(), 'm-loop', [
            'prompt' => 'Lis le brief', 'sources' => [], 'collaborators' => [], 'context_revoked' => false,
            'credit_cap' => 100, 'session_id' => 's_400', 'created_by_trigger' => 'process', 'charged_credits' => null,
            'configuration' => ['model' => 'test', 'connections' => [], 'profile' => ['provider' => 'anthropic_managed_agents', 'credits' => ['credits_per_usd' => 10]]],
        ], status: 'running');
        $run = $this->store->create('run', $mission['workspace_id'], $mission['owner_id'], 'run-loop', [], $mission['id'], 'active');

        // Attempts 1 and 2 stay retryable (reconciliation), attempt 3 stops the mission cleanly.
        self::assertFalse($runner->tick($run['id']));
        self::assertSame('reconciliation', $this->store->get($mission['id'])['status']);
        self::assertSame(1, $this->store->get($mission['id'])['payload']['repeated_error']['count']);

        self::assertFalse($runner->tick($run['id']));
        self::assertSame('reconciliation', $this->store->get($mission['id'])['status']);
        self::assertSame(2, $this->store->get($mission['id'])['payload']['repeated_error']['count']);

        self::assertTrue($runner->tick($run['id']), '3rd consecutive anthropic_http_400 must terminate the run');
        $stopped = $this->store->get($mission['id']);
        self::assertSame('failed', $stopped['status']);
        self::assertSame('anthropic_http_400', $stopped['payload']['error']);
        self::assertTrue($stopped['payload']['stopped_on_repeated_error']);
        self::assertNotEmpty($stopped['payload']['failure_reason']);
        self::assertStringNotContainsString('anthropic_http_400', $stopped['payload']['failure_reason']);
        self::assertSame('done', $this->store->get($run['id'])['status']);
        self::assertSame(3, $calls);
    }

    public function testBlockedProcessNotifiesBothStepOwnerAndLauncherInMyTasksAndClosesOnUnblock(): void
    {
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();
        $ownerId = (string) $this->stepOwner->getId();
        $createdTasks = [];

        $taskRepo = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $taskRepo->method('add')->willReturnCallback(static function (WorkFolderTaskEntity $task) use (&$createdTasks, $taskRepo): WorkFolderTaskRepositoryInterface {
            $createdTasks[(string) $task->getId()] = $task;
            return $taskRepo;
        });
        $taskRepo->method('ofId')->willReturnCallback(static function ($id) use (&$createdTasks): WorkFolderTaskEntity {
            return $createdTasks[(string) $id] ?? throw new \RuntimeException('task not found');
        });
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$this->launcher, $this->stepOwner]);
        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(static fn ($person, callable $line): string => (string) $line());

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class, $id) => (string) $id === $ownerId ? $this->stepOwner : ((string) $id === $launcherId ? $this->launcher : null));

        $steps = new ProcessSteps(
            $taskRepo,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $notices,
            $this->store,
            $em,
        );
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($this->folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturnCallback(fn ($id) => (string) $id === $ownerId ? $this->stepOwner : $this->launcher);
        $runs = new ProcessRuns(
            $this->store,
            new ProcessTemplates($this->store),
            $steps,
            $folders,
            $this->createMock(WorkFolderService::class),
            $users,
            $taskRepo,
        );

        $mission = $this->store->create('mission', $ws, $ownerId, 'm-err', [
            'created_by_trigger' => 'process',
            'error' => 'anthropic_http_400',
            'failure_reason' => 'The Agent’s engine refused the request 3 times in a row (anthropic_http_400). The work was stopped.',
            'stopped_on_repeated_error' => true,
        ], status: 'failed');

        $run = $this->store->create(ProcessRuns::KIND, $ws, $launcherId, 'run-err', [
            'process_id' => 'p1', 'name' => 'Introduction prospect',
            'folder_id' => (string) $this->folder->getId(), 'task_folder_id' => (string) $this->folder->getId(),
            'launcher_id' => $launcherId,
            'nodes' => [
                'start' => ['id' => 'start', 'type' => 'start', 'label' => 'Début', 'config' => []],
                'analyze' => ['id' => 'analyze', 'type' => 'agent', 'label' => 'Lire le brief', 'config' => [
                    'agent_id' => 'ag', 'prompt' => 'Lis.', 'who' => ['type' => 'user', 'id' => $ownerId],
                ]],
                'end' => ['id' => 'end', 'type' => 'end', 'label' => 'Fin', 'config' => []],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'analyze', 'port' => 'next'],
                ['from' => 'analyze', 'to' => 'end', 'port' => 'next'],
            ],
            'steps' => ['analyze' => ['status' => 'active', 'started_at' => time(), 'count' => 1, 'mission_id' => $mission['id']]],
            'history' => [], 'started_at' => time(), 'answers' => [],
        ], (string) $this->folder->getId(), 'active');

        $blocked = $runs->advance($run);
        self::assertSame('blocked', $blocked['status']);
        $incidentIds = $blocked['payload']['steps']['analyze']['incident_task_ids'] ?? [];
        self::assertCount(2, $incidentIds, 'Both the step owner and the launcher get an alert task in My tasks');

        $recipients = array_map(static fn (string $id): string => (string) $createdTasks[$id]->getAssignee()?->getId(), $incidentIds);
        sort($recipients);
        $expected = [$launcherId, $ownerId];
        sort($expected);
        self::assertSame($expected, $recipients);

        foreach ($incidentIds as $id) {
            $task = $createdTasks[$id];
            self::assertSame('incident', $task->getMetadata()['process_kind']);
            self::assertTrue($task->getMetadata()['process_incident']['blocked']);
            self::assertStringContainsString('anthropic_http_400', (string) $task->getDescription());
        }

        // Skipping/unblocking the step closes both incident tasks cleanly.
        $unblocked = $runs->unblock($blocked, 'analyze', $this->launcher, false);
        self::assertSame('done', $unblocked['status']);
        foreach ($incidentIds as $id) {
            self::assertSame(WorkFolderTaskStatus::DONE, $createdTasks[$id]->getStatus());
        }
    }

    public function testErrorLimitResetsWhenProviderRecoversOrCodeChanges(): void
    {
        $m = ['payload' => []];
        $r1 = MissionErrorLimit::track($m, 'anthropic_http_400', 3);
        self::assertFalse($r1['stopped']);
        $r2 = MissionErrorLimit::track($r1['mission'], 'anthropic_http_500', 3);
        self::assertSame(1, $r2['count']);
        $cleared = MissionErrorLimit::clear($r2['mission']);
        self::assertArrayNotHasKey('repeated_error', $cleared['payload']);
    }

    /** An outage is waited for, however it shows; it ends the work only when it lasts, or when the person stops it. */
    public function testAnEngineThatDoesNotAnswerIsWaitedFor(): void
    {
        $mission = ['payload' => []];
        foreach (['anthropic_http_503', 'connection_timeout', 'anthropic_http_529', 'anthropic_timeout'] as $code) {
            $tracked = MissionErrorLimit::track($mission, $code, 3);
            self::assertFalse($tracked['stopped']);
            $mission = $tracked['mission'];
        }
        self::assertSame(4, $tracked['count']);

        $stopping = $mission;
        $stopping['payload']['cancel_requested'] = true;
        self::assertTrue(MissionErrorLimit::track($stopping, 'anthropic_http_503', 3)['stopped']);

        $mission['payload']['repeated_error']['first_at'] -= MissionErrorLimit::PATIENCE;
        $over = MissionErrorLimit::track($mission, 'anthropic_http_503', 3);
        self::assertTrue($over['stopped']);
        self::assertStringNotContainsString('503', $over['readable']);
        self::assertSame('connection_timeout', MissionErrorLimit::reason(new TransportException('reset')));
        self::assertSame('provider_or_worker_unavailable', MissionErrorLimit::reason(new \TypeError('bug')));
    }

    /** An empty service account stops at the first refusal and says so without a technical code (20/12). */
    public function testAnEmptyServiceAccountStopsAtOnceInPlainWords(): void
    {
        $tracked = MissionErrorLimit::track(['payload' => []], 'usage_limit_exceeded', 3, static fn (string $tpl, array $params): string => strtr($tpl, $params));

        self::assertTrue($tracked['stopped']);
        self::assertStringContainsString('Your admin must check it', $tracked['readable']);
        self::assertStringNotContainsString('usage_limit_exceeded', $tracked['mission']['payload']['failure_reason']);
    }
}
