<?php

declare(strict_types=1);

namespace Tests\Support;

use AgentWork\Application\{AgentAudience, AgentComposition, AgentConnectors, AgentDefinitions, MissionTools};
use AgentWork\Application\{ProcessSheet, ProcessSheetCheck, SavoirFaire};
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Billing\Domain\Entities\{PlanEntity, SubscriptionEntity};
use Billing\Domain\ValueObjects\{BillingCycle, PlanConfig, Price, Title};
use Composio\Application\{ComposioActionKind, ComposioToolkits};
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\{ComposioCatalog, ComposioClient};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\{RequestFactory, Response, StreamFactory};
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Infrastructure\Client\McpClient;
use Mcp\Infrastructure\Client\ProtocolMemory;
use Mcp\Infrastructure\Tools\ToolRunner;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessActions, ProcessDrafts, ProcessRuns, ProcessSteps, ProcessTemplates, TaskNotices, UtilityModelJson};
use Psr\Http\Client\ClientInterface;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * A whole connected process on the real engine, without a network: a fictitious application « registre », an Agent
 * whose results are written by the test, tasks kept in memory. For the tests of the plan « 4 correctifs » (28/12).
 */
trait ConnectedFlow
{
    /** The applications the plan opens, those of the test's own servers included. */
    private const PLAN = ['composio' => true, 'composio_write' => true, 'connectors' => true];

    private MissionStore $store;
    private UserEntity $owner;
    private WorkspaceEntity $workspace;
    private WorkFolderEntity $folder;
    private AgentDefinitions $agents;
    private AgentAudience $audience;
    private ProcessTemplates $templates;
    private ProcessDrafts $drafts;
    private ProcessSheet $sheets;
    private ProcessActions $actions;
    private ProcessSteps $steps;
    private ProcessRuns $runs;
    private ?ComposioConnectionEntity $connection = null;
    /** @var list<ComposioConnectionEntity> the accounts of the other people */
    private array $others = [];
    private AgentConnectors $agentApps;
    private EntityManagerInterface $entities;
    private ConnectorsFixture $connectors;
    private RuntimeProfile $runtime;
    /** @var list<array{action:string,arguments:array<string,mixed>,account:string}> */
    private array $calls = [];
    /** @var array<string, WorkFolderTaskEntity> */
    private array $tasks = [];
    /** @var array<string, list<mixed>> what the application answers to each action, in turn; the last one stays */
    private array $says = [];
    /** @var list<array<string,string>|null> what the Agent hands on at each of its turns; null: it fails */
    private array $hands = [];
    /** @var list<string> what the Agent was asked */
    private array $asked = [];
    /** @var array<string, array<string,mixed>> the fields of each action */
    private array $schema = [];

    private function boot(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);
        [$this->owner] = Fixtures::userAndWorkspace();
        $this->workspace = $this->owner->createWorkspace(new Name('Essai'));
        $this->subscribe(self::PLAN);
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Dossier fictif', $this->owner);
        $this->agents = new AgentDefinitions($this->store, $this->composition());
        $this->audience = new AgentAudience($this->store);
        $this->templates = new ProcessTemplates($this->store);
        $entityManager = $this->entities = $this->createMock(EntityManagerInterface::class);
        $generator = new UtilityModelJson(
            $this->createMock(\Ai\Domain\Services\AiServiceFactoryInterface::class),
            $this->createMock(\Psr\EventDispatcher\EventDispatcherInterface::class),
            $entityManager,
        );
        $this->drafts = new ProcessDrafts($generator, $this->audience, $this->templates);
        $text = ['type' => 'string'];
        $this->schema += [
            'REGISTRE_GET_PIECE' => ['properties' => ['dossier' => $text], 'required' => ['dossier']],
            'REGISTRE_CREATE_DRAFT' => [
                'properties' => ['reference' => $text, 'resultat' => $text, 'note' => $text],
                'required' => ['reference', 'resultat'],
            ],
        ];
        $this->says += [
            'REGISTRE_GET_PIECE' => [['piece' => ['id' => 'FAC-42']]],
            'REGISTRE_CREATE_DRAFT' => [['id' => 'BR-007']],
        ];
        $this->actions = $this->fictitiousActions();
        $method = (new ReflectionClass(SavoirFaire::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($method, 'em'))->setValue($method, $entityManager);
        $check = new ProcessSheetCheck(
            $this->agents,
            $this->drafts,
            $this->templates,
            $this->agentApps,
            $this->connectors->agents,
            $this->actions,
        );
        $this->sheets = new ProcessSheet($this->agents, $method, $this->drafts, $this->templates, $this->store, $check);
        $this->engine($entityManager);
    }

    /** @param array<string,bool> $tools */
    private function subscribe(array $tools): void
    {
        $plan = new PlanEntity(new Title('Test'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig([
            'owned_agents' => 5, 'tools' => $tools, 'connectors' => ['catalogue' => null, 'custom_cap' => null],
        ]));
        $this->workspace->subscribe(new SubscriptionEntity($this->workspace, $plan->getSnapshot()));
    }

    private function composition(): AgentComposition
    {
        $profile = [
            'provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Essai.', 'tools' => [],
            'environment' => ['type' => 'none'],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0],
        ];
        $profile['qualification'] = [
            'kind' => 'real', 'passed' => true, 'evidence' => 'fixture',
            'fingerprint' => RuntimeProfile::combination('gpt-agent', $profile),
        ];
        $owner = (string) $this->owner->getId();
        $kept = ['model' => 'gpt-agent', 'profile' => $profile];
        $this->store->create('runtime_profile', 'platform', $owner, 'gpt-agent', $kept, status: 'published');
        $runtime = $this->runtime = new RuntimeProfile([
            'enabled' => true, 'stage' => 'recette', 'workspace_ids' => [(string) $this->workspace->getId()],
            'max_concurrent_missions' => 5, 'worker_concurrency' => 1, 'poll_seconds' => 1, 'max_mission_seconds' => 60,
            'models' => ['gpt-agent' => $profile],
        ], $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        $runtime->configure('client_base', [Provider::OPENAI => ['environment' => $environment, 'resources' => []]], $owner);

        return new AgentComposition($runtime, $this->store);
    }

    private function fictitiousActions(): ProcessActions
    {
        $this->connection = new ComposioConnectionEntity($this->workspace, $this->owner, 'registre');
        $this->connection->activate('compte_fictif');
        $this->connection->setPermission('REGISTRE_CREATE_DRAFT', ComposioConnectionEntity::ALWAYS, false);
        $connections = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $list = fn (mixed $person): array => array_values(array_filter(
            [$this->connection, ...$this->others],
            static fn (?ComposioConnectionEntity $one): bool => (string) $one?->getUser()->getId() === (string) $person,
        ));
        $connections->method('listForUser')->willReturnCallback(static fn ($workspace, $user): array => $list($user));
        $connections->method('findForUserAndToolkit')->willReturnCallback(
            static fn ($workspace, $user, $toolkit): ?ComposioConnectionEntity => array_values(array_filter(
                $list($user),
                static fn (ComposioConnectionEntity $one): bool => $one->getToolkit() === $toolkit,
            ))[0] ?? null,
        );
        $this->connectors = new ConnectorsFixture($this->createMock(ConnectorRepositoryInterface::class));
        $server = new FakeMcpServer(function (string $tool, array $arguments): array {
            $said = $this->answered($tool, $arguments, 'mcp');

            return isset($said['isError']) ? $said : ['structuredContent' => $said, 'content' => []];
        });

        $toolkits = new ComposioToolkits(['registre' => ['mode' => 'write'], 'agenda' => ['mode' => 'read']]);
        $catalog = $this->catalog();
        $this->agentApps = new AgentConnectors($catalog, $connections, $toolkits, new ComposioActionKind());

        return new ProcessActions(
            $catalog,
            $connections,
            $toolkits,
            new ComposioActionKind(),
            $this->connectors->connections,
            new ToolRunner(
                new McpClient($server, new RequestFactory(), new StreamFactory()),
                $this->connectors->credentials,
                new ProtocolMemory(),
            ),
            policy: new ConnectorPolicy($this->createMock(ConnectorRepositoryInterface::class), true, true),
        );
    }

    private function catalog(): ComposioCatalog
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(function ($request) {
            $body = ['items' => []];
            foreach ($this->schema as $slug => $parameters) {
                $body['items'][] = [
                    'slug' => $slug, 'description' => str_contains($slug, 'GET') ? 'Read a document' : 'Create a draft',
                    'input_parameters' => ['type' => 'object'] + $parameters,
                ];
            }
            if ($request->getMethod() === 'POST') {
                $sent = json_decode((string) $request->getBody(), true);
                $slug = basename($request->getUri()->getPath());
                $said = $this->answered($slug, $sent['arguments'], $sent['connected_account_id']);
                $body = isset($said['successful']) ? $said : ['successful' => true, 'data' => $said];
            }
            $response = new Response('php://memory', 200);
            $response->getBody()->write((string) json_encode($body));
            $response->getBody()->rewind();

            return $response;
        });

        return new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'simulation'));
    }

    /** What the application answers to this call, noted; a failure of the network is thrown. */
    private function answered(string $action, array $arguments, string $account): array
    {
        $this->calls[] = ['action' => $action, 'arguments' => $arguments, 'account' => $account];
        $said = count($this->says[$action]) > 1 ? array_shift($this->says[$action]) : $this->says[$action][0];

        return $said instanceof Throwable ? throw $said : $said;
    }

    /** The same application reached by MCP: « registre-mcp », with the actions of $this->schema. */
    private function connectMcp(): ConnectionEntity
    {
        $tools = [];
        foreach ($this->schema as $name => $parameters) {
            $tools[] = [
                'name' => $name, 'description' => 'Essai.', 'inputSchema' => ['type' => 'object'] + $parameters,
                'annotations' => ['readOnlyHint' => str_contains($name, 'GET')],
            ];
        }

        return $this->connectors->connection($this->workspace, $this->owner, 'registre-mcp', more: $tools);
    }

    /** Someone else of the workspace. */
    private function member(string $name): UserEntity
    {
        $member = new UserEntity(new Email(strtolower($name) . '@example.test'), new FirstName($name), new LastName('Essai'));
        $this->workspace->addUser($member);

        return $member;
    }

    /**
     * Who the owner lets make the processes, and use each Agent.
     *
     * @param list<UserEntity> $makers
     * @param array<string,list<UserEntity>> $agents
     */
    private function allow(array $makers, array $agents = []): void
    {
        $users = static fn (array $people): array => ['users' => array_map(static fn (UserEntity $one): string => (string) $one->getId(), $people)];
        $this->audience->save($this->workspace, $this->owner, ['positions' => [], 'members' => [], 'agents' => [
            AgentAudience::PROCESS_MAKERS => $users($makers),
        ] + array_map($users, $agents)], array_keys($agents));
    }

    /** An Agent of the owner that works alone. */
    private function agent(string $name, array $more = []): string
    {
        return (string) $this->agents->saveForWorkspace($this->owner, $this->workspace, $more + [
            'name' => $name, 'role' => 'Relecture', 'usage' => '', 'model' => 'gpt-agent', 'status' => true,
            'instructions' => 'Contrôle la pièce du dossier et rends ton statut.',
            'automation' => ['enabled' => true, 'max_credits' => 500],
        ], $name)['id'];
    }

    private function engine(EntityManagerInterface $entityManager): void
    {
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(function (WorkFolderTaskEntity $task) use ($tasks) {
            $this->tasks[(string) $task->getId()] = $task;

            return $tasks;
        });
        $tasks->method('ofId')->willReturnCallback(fn ($taskId): WorkFolderTaskEntity => $this->tasks[(string) $taskId]);
        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(static fn ($user, callable $work): mixed => $work());
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturnCallback(fn (): array => [$this->owner]);
        $this->steps = $this->getMockBuilder(ProcessSteps::class)->setConstructorArgs([
            $tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees, $notices,
            $this->store, $entityManager, null, $this->agents, null, null, $this->actions,
        ])->onlyMethods(['createAgentMission'])->getMock();
        $this->steps->method('createAgentMission')->willReturnCallback($this->mission(...));
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturnCallback(fn (): WorkFolderEntity => $this->folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturnCallback(fn (): UserEntity => $this->owner);
        $service = $this->createMock(WorkFolderService::class);
        $this->runs = new ProcessRuns($this->store, $this->templates, $this->steps, $folders, $service, $users, $tasks);
    }

    /** The Agent's turn: it ends at once, with what the test says it hands on. */
    private function mission(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->asked[] = $input['prompt'];
        $given = $this->hands === [] ? [] : array_shift($this->hands);
        $where = (string) $workspace->getId();
        $who = (string) $user->getId();
        $mission = $this->store->create('mission', $where, $who, $key, [
            'configuration' => [], 'sources' => $input['sources'], 'prompt' => $input['prompt'],
        ], status: $given === null ? 'failed' : 'succeeded');
        if (($given ?? []) !== []) {
            $results = [];
            foreach ($given as $name => $value) {
                $results[] = ['name' => $name, 'value' => $value];
            }
            $output = json_encode(['handed_on' => MissionTools::handedOn($input['gives'], ['results' => $results])]);
            $this->store->create('operation', $where, $who, $key . ':results', [
                'name' => MissionTools::RESULTS, 'result' => ['output' => $output],
            ], $mission['id'], 'done');
        }

        return $mission;
    }

    /** The sheet of the reference scenario: read, examine, decide, prepare a draft, have it read again. */
    private static function sheetText(string $draftSettings = ''): string
    {
        return <<<TEXT
            [Processus : Préparer un brouillon comptable]
            [Action #lire : Lire une pièce ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « Client fictif » ; rend : Référence = piece.id ; si échec → #reprise]
            [Agent : Examiner la pièce ; agent : Assistant ; qui : @lanceur ; consigne : « Contrôle {Référence} dans le dossier. » ; rend : État (Valide / Anomalie) ; si échec → #reprise]
            [Si : {État} = Valide ; si oui → #operation ; si non → #reprise]
            [Action #operation : Préparer un brouillon ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « {État} »{$draftSettings} ; rend : Brouillon = id ; si échec → #reprise]
            [Tâche #suite : Relire {Brouillon} ; qui : @lanceur] → #fin
            [Tâche #reprise : Reprendre le dossier ; qui : @lanceur]
            [Fin #fin]
            TEXT;
    }

    /** Publishes a process written as tagged text, with the Agent « Assistant » made beforehand. */
    private function published(string $text): array
    {
        $agents = [];
        foreach ($this->agents->ownedBy($this->owner, $this->workspace) as $agent) {
            $agents[] = ['id' => (string) $agent['id'], 'name' => (string) $agent['name']];
        }
        if ($agents === []) {
            $agents = [['id' => $this->agent('Assistant'), 'name' => 'Assistant']];
        }
        $drawing = $this->drafts->draw($this->workspace, $text, $agents, 'fr-FR');

        return $this->templates->save((string) $this->workspace->getId(), (string) $this->owner->getId(), $drawing);
    }

    /** @param array<string,string> $answers */
    private function launched(string $text, array $answers = []): array
    {
        return $this->runs->launch($this->published($text)['id'], $this->folder, $this->owner, answers: $answers);
    }

    /** Says yes or no to the approval of a block, as whoever launched. */
    private function decided(array $run, string $label, bool $yes): array
    {
        return $this->runs->decide($run, self::nodeOf($run, $label), $this->owner, $yes, '');
    }

    /** The step of the block whose name starts so, as the run keeps it. */
    private static function stepOf(array $run, string $label): ?array
    {
        $nodeId = self::nodeOf($run, $label);

        return $run['payload']['steps'][$nodeId] ?? null;
    }

    private static function nodeOf(array $run, string $label): string
    {
        foreach ($run['payload']['nodes'] as $nodeId => $node) {
            if (str_starts_with((string) $node['label'], $label)) {
                return (string) $nodeId;
            }
        }
        self::fail('No block « ' . $label . ' ».');
    }

    /** @return list<array<string,mixed>> the fields each call of this action was sent */
    private function sent(string $action): array
    {
        return array_values(array_column(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['action'] === $action,
        ), 'arguments'));
    }
}
