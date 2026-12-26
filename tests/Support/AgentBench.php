<?php

declare(strict_types=1);

namespace Tests\Support;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use Access\Domain\ValueObjects\ResourceType;
use AgentWork\Application\{AgentComposition, AgentDefinitions, ClaudeMissionRunner, ConnectionGrants, MissionAccess};
use AgentWork\Application\{MissionArtifacts, MissionConfigurations, MissionGatewayToken};
use AgentWork\Application\{MissionInputs, MissionMembership, MissionPreparations, MissionRunner, MissionService};
use AgentWork\Application\{MissionToolRegistryInterface, MissionTools, MissionUploads, OperationGateway};
use AgentWork\Application\Provider\ProviderRegistry;
use AgentWork\Domain\{AuthorizationMode, Provider};
use AgentWork\Infrastructure\Anthropic\{Cleanup, ManagedAgentsClient, Outbox, Resources, SessionConfiguration};
use AgentWork\Infrastructure\Anthropic\{SessionContinuation, SessionProvider};
use AgentWork\Infrastructure\Chat\{AgentToolProvider, SuggestFollowUpsTool};
use AgentWork\Infrastructure\OpenAi;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\Temporal\MissionWorkflowLauncher;
use Ai\Application\Services\Context\ConversationTranscript;
use Ai\Domain\Entities\{AbstractLibraryItemEntity, ArtifactEntity, ConversationEntity, DocumentEntity};
use Ai\Domain\Entities\{EditorDocumentRevisionEntity, MessageEntity};
use Ai\Domain\ValueObjects\{Content, Model, Quote};
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart, ToolPart};
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\{ObjectKey, Size, Storage, Url};
use File\Infrastructure\FileService;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\{AdminRoleEntity, UserEntity};
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A whole conversation between a person and an Agent: Portia's own code from the message to the answer, with the
 * engine played by FakeClaude. For a TestCase; call openBench() in setUp().
 */
trait AgentBench
{
    private const ACTIONS = [
        'read_sales' => ['label' => 'Lire les ventes', 'read_only' => true, 'credits' => 2],
        'send_mail' => ['label' => 'Envoyer un e-mail', 'read_only' => false, 'credits' => 4],
        'create_project' => ['label' => 'Créer un projet', 'read_only' => false, 'credits' => 0],
    ];

    protected MissionStore $store;
    protected FakeClaude $claude;
    protected UserEntity $person;
    protected WorkspaceEntity $workspace;
    protected ConversationEntity $conversation;
    protected string $agentId;
    /** @var list<array{0:string,1:array<string,mixed>}> what Portia carried out for the Agent */
    protected array $carriedOut = [];
    /** What the separate review of the documents finds: (answer, documents) → errors, credits. */
    protected ?\Closure $proofreads = null;
    /** The credits set aside for the works, and what each of them cost: `$this->credits->charged`. */
    protected CreditLedger $credits;
    /** @var array<string,AbstractLibraryItemEntity> */
    protected array $library = [];
    /** @var array<string,string> what each stored file holds, by its key */
    protected array $stored = [];
    /** @var list<EditorDocumentRevisionEntity> the versions kept of the documents, oldest first */
    protected array $versions = [];
    /** @var array<string,UserEntity> */
    protected array $people = [];
    /** @var array<string,WorkFolderEntity> */
    protected array $projects = [];
    /** @var list<ResourceAccessGrantEntity> what was shared, and with whom */
    protected array $grants = [];
    /** A tool that breaks: its name, and what it throws or does instead. */
    protected array $broken = [];
    /** Woken at once each time the person acts. */
    protected MissionWorkflowLauncher $launcher;
    protected OperationGateway $gateway;
    protected MissionService $missions;
    protected MissionPreparations $preparations;
    protected AgentDefinitions $definitions;
    protected MissionRunner $runner;
    protected Cleanup $cleanup;
    protected MissionAccess $access;
    protected MissionArtifacts $artifacts;
    protected MissionInputs $inputs;
    protected Connection $db;
    private RuntimeProfile $runtime;
    private ManagedAgentsClient $engine;
    private MissionUploads $uploads;
    private FileService $files;

    protected function openBench(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        // What a finished work costs is added to its conversation.
        $db->executeStatement('CREATE TABLE library_item'
            . ' (id BLOB PRIMARY KEY, workspace_id BLOB, discr TEXT, used_credit_count NUMERIC)');
        $this->db = $db;
        $this->store = new MissionStore($db);
        $this->claude = new FakeClaude();
        $this->launcher = new class extends MissionWorkflowLauncher {
            public int $woken = 0;

            public function start(string $runId, int $pollSeconds): void
            {
                ++$this->woken;
            }
        };
        [$this->carriedOut, $this->library, $this->people, $this->broken] = [[], [], [], []];
        [$this->projects, $this->grants, $this->versions] = [[], [], []];
        $this->credits = new CreditLedger();
        $this->person = new UserEntity(new Email('claire@example.test'), new FirstName('Claire'), new LastName('Martin'));
        $this->person->setAdminRole(AdminRoleEntity::superAdministrator());
        $this->people[(string) $this->person->getId()] = $this->person;
        $this->workspace = $this->person->getCurrentWorkspace();
        $this->workspace->setCreditCount(new CreditCount(100000));
        $this->conversation = $this->newConversation();
        $profile = $this->profile();
        $this->store->create('runtime_profile', 'platform', (string) $this->person->getId(), 'claude-opus-5-6',
            ['model' => 'claude-opus-5-6', 'profile' => $profile], status: 'published');
        $this->assemble();
        $this->agentId = $this->newAgent('Portia', 'Fait ce qu’on lui demande.');
    }

    /** Everything again from what the database holds: what a restarted server does. */
    protected function assemble(): void
    {
        $this->runtime = new RuntimeProfile(['enabled' => true, 'stage' => 'recette',
            'workspace_ids' => [(string) $this->workspace->getId()], 'max_concurrent_missions' => 5,
            'max_concurrent_workspace_missions' => 5, 'worker_concurrency' => 1, 'poll_seconds' => 1,
            'max_mission_seconds' => 3600, 'trace_retention_days' => 1], $this->store);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('find')->willReturnCallback(fn (string $class, mixed $id): ?object => match (true) {
            $class === UserEntity::class => $this->people[(string) $id] ?? null,
            $class === WorkspaceEntity::class && (string) $id === (string) $this->workspace->getId() => $this->workspace,
            is_a($class, AbstractLibraryItemEntity::class, true) =>
                ($this->library[(string) $id] ?? null) instanceof $class ? $this->library[(string) $id] : null,
            $class === WorkFolderEntity::class => $this->projects[(string) $id] ?? null,
            default => null,
        });
        $membership = new MissionMembership($manager, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturnCallback(fn (ResourceType $type, Id $id): array => array_values(
            array_filter($this->grants, static fn (ResourceAccessGrantEntity $grant): bool =>
                $grant->getResourceType() === $type && $grant->getResourceId()->equals($id)),
        ));
        $this->access = new MissionAccess($manager, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()),
            $membership, new ConnectionGrants($this->store, $manager, $membership));
        $http = $this->claude->client();
        $this->engine = new ManagedAgentsClient($http, 'test');
        $openai = new OpenAi\AgentsClient($http, 'test');
        $provider = new SessionProvider($this->engine);
        $registry = new ProviderRegistry(new OpenAi\SessionProvider($openai), $provider);
        $manager->method('persist')->willReturnCallback(function (object $new): void {
            if ($new instanceof DocumentEntity || $new instanceof ArtifactEntity) {
                $this->library[(string) $new->getId()] = $new;
            } elseif ($new instanceof ResourceAccessGrantEntity) {
                $this->grants[] = $new;
            } elseif ($new instanceof EditorDocumentRevisionEntity) {
                $this->versions[] = $new;
                // Doctrine fills the other side of the relation from the database.
                (fn () => $this->revisions->add($new))->call($new->getDocument());
            }
        });
        $storage = $this->createMock(PrivateStorageInterface::class);
        $storage->method('writeStream')->willReturnCallback(function (string $path, mixed $stream): void {
            $this->stored[$path] = (string) stream_get_contents($stream);
        });
        $storage->method('write')->willReturnCallback(function (string $path, string $bytes): void {
            $this->stored[$path] = $bytes;
        });
        $storage->method('read')->willReturnCallback(fn (string $path): string => $this->stored[$path]);
        $this->uploads = new MissionUploads($this->store, $this->access, $manager, $storage);
        $this->files = $this->createMock(FileService::class);
        $this->files->method('getFileContents')->willReturnCallback(
            fn (FileEntity $file): string => $this->stored[$file->getObjectKey()->value],
        );
        $this->files->method('getFileStream')->willReturnCallback(function (FileEntity $file): mixed {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $this->stored[$file->getObjectKey()->value]);
            rewind($stream);

            return $stream;
        });
        $inputs = new MissionInputs($this->access, $this->files, $this->store, $openai, providers: $registry,
            transcript: new ConversationTranscript(agentWorks: new MissionPreparations($this->store, $this->access)));
        $this->inputs = $inputs;
        // The real readers of files; the one that opens an address is never used here.
        $readers = $this->createMock(\Psr\Container\ContainerInterface::class);
        $readers->method('get')->willReturnCallback(static fn (string $reader): object => new $reader());
        $fetcher = new \ReflectionClass(\Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher::class);
        $reader = new \Ai\Infrastructure\Services\DocumentReader\DocumentReader(
            $fetcher->newInstanceWithoutConstructor(),
            $readers,
        );
        $this->artifacts = new MissionArtifacts(
            $this->store,
            $this->access,
            $manager,
            $storage,
            $openai,
            $registry,
            reader: $reader,
        );
        $this->artifacts->settling = 0;
        $tools = $this->tools();
        $configuration = new SessionConfiguration($this->runtime, new Resources($this->store, $this->engine), $this->engine,
            new MissionGatewayToken(), $inputs, $tools);
        $this->gateway = new OperationGateway($this->store, $tools, $this->access, $this->runtime, $this->credits,
            launcher: $this->launcher);
        $reviewer = $this->createStub(\AgentWork\Application\MissionApprovalReviewerInterface::class);
        $reviewer->method('proofread')->willReturnCallback(
            fn (array $mission, string $answer, array $documents): array => $this->proofreads === null
                ? ['errors' => [], 'credits' => 0.0]
                : ($this->proofreads)($answer, $documents),
        );
        $claude = new ClaudeMissionRunner($this->store, $this->runtime, $this->access, $this->engine, $configuration, $provider,
            new Outbox($this->store, $this->engine), $this->gateway, $this->artifacts, $this->credits,
            continuation: new SessionContinuation($this->store, $this->engine, $configuration),
            reviewer: $reviewer);
        $this->runner = new MissionRunner($this->store, $this->access, $this->runtime, $openai,
            new OpenAi\SessionConfiguration($this->runtime, $tools), $this->gateway, $this->artifacts, $this->credits,
            $claude);
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $this->definitions = new AgentDefinitions($this->store, new AgentComposition($this->runtime, $this->store), $models);
        $this->missions = new MissionService($this->store, $this->access, $this->runtime, $this->credits, $models,
            new MissionConfigurations($this->store, $this->access, $this->runtime), $inputs, $openai, $registry,
            agentDefinitions: $this->definitions, claude: $this->engine, launcher: $this->launcher,
            operations: $this->gateway);
        $this->preparations = new MissionPreparations($this->store, $this->access, $this->definitions);
        $this->cleanup = new Cleanup($this->store, $this->engine, $provider);
    }

    /** Another member of the workspace. */
    protected function newColleague(string $name): UserEntity
    {
        $colleague = new UserEntity(new Email($name . '@example.test'), new FirstName($name), new LastName('Durand'));
        $this->workspace->addUser($colleague);

        return $this->people[(string) $colleague->getId()] = $colleague;
    }

    /** A project of that person's, chosen for the conversation. */
    protected function newProject(string $name, UserEntity $owner): WorkFolderEntity
    {
        $project = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, $name, $owner);
        $this->conversation->addMeta('work_folder_id', (string) $project->getId());

        return $this->projects[(string) $project->getId()] = $project;
    }

    protected function newConversation(): ConversationEntity
    {
        $conversation = new ConversationEntity($this->workspace, $this->person);

        return $this->library[(string) $conversation->getId()] = $conversation;
    }

    protected function newDocument(string $title, string $text): DocumentEntity
    {
        $document = Fixtures::document($this->workspace, $this->person, $title);
        $document->setContent(new Content($text));

        return $this->library[(string) $document->getId()] = $document;
    }

    protected function newPhoto(string $name, string $bytes): DocumentEntity
    {
        $photo = $this->newDocument($name, '');
        $photo->attachFile($this->newFile($name, $bytes));
        $photo->addMeta('agent_input_mime', (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes));

        return $photo;
    }

    /** A file the person joins to a message. */
    protected function newFile(string $name, string $bytes): FileEntity
    {
        $file = new FileEntity(new Storage('test'), new ObjectKey($name), new Url(), new Size(strlen($bytes)));
        $file->addMeta('name', $name);
        $this->stored[$name] = $bytes;

        return $file;
    }

    protected function newAgent(string $name, string $instructions, array $more = []): string
    {
        return $this->definitions->save($this->person, $more + [
            'name' => $name, 'description' => $instructions, 'provider' => Provider::ANTHROPIC, 'model' => 'claude-opus-5-6',
            'instructions' => $instructions, 'resources' => [], 'status' => true,
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, $this->profile()['environment']]),
            'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::AUTO, AuthorizationMode::BYPASS, AuthorizationMode::PLAN],
            'tools' => array_keys($this->profile()['tools']),
        ], 'agent-' . $name)['id'];
    }

    // ---- The conversation ----------------------------------------------------------------------------------------

    /** The person writes in the conversation, after its last message or after the one given. */
    protected function write(string $text, array $request = [], ?MessageEntity $after = null, string $quote = ''): MessageEntity
    {
        $message = MessageEntity::userMessage($this->conversation, new Content($text), $this->person, new Model('chat'),
            new CreditCount(0), $after ?? $this->conversation->getLastMessage(), quote: new Quote($quote));
        $message->addMeta('agent_request', $request + ['authorization_mode' => AuthorizationMode::MANUAL]);

        return $message;
    }

    /** The Chat answers a message itself; with a button, it offers to hand the request to an Agent. */
    protected function chatAnswers(MessageEntity $message, string $text, ?string $button = null): MessageEntity
    {
        $offer = ['label' => $button, 'kind' => 'prompt', 'agent_id' => $this->agentId];
        $answer = $button === null ? new Content($text) : new PartCollection([new TextPart($text),
            new ToolPart('offer', 'suggest_follow_ups', [], 'result', SuggestFollowUpsTool::buildPayload([$offer]))]);

        return MessageEntity::assistantMessage($this->conversation, $answer, $message, new CreditCount(0), new Model('chat'));
    }

    /** The person gives a message to an Agent: the work it starts. */
    protected function give(string|MessageEntity $message, array $request = [], ?string $agentId = null, array $more = []): array
    {
        $agentId ??= $this->agentId;
        if (is_string($message)) {
            $message = $this->write($message, $request + ['agent_id' => $agentId]);
        }
        $result = $this->chat()->run($message, $more + ['agent_id' => $agentId, 'task' => (string) $message->getText()]);
        self::assertSame('started', $result['status'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->chatAnswers($message, 'Je confie cela à ' . $result['agent'] . '.');

        return $this->work($result['mission_id']);
    }

    /** The provider remembers whose Agents a message sees: a new one for each request, as in the application. */
    protected function chat(): AgentToolProvider
    {
        return new AgentToolProvider($this->runtime, $this->definitions, $this->preparations, $this->missions, $this->store,
            $this->uploads, $this->files, access: $this->access, artifacts: $this->artifacts);
    }

    // ---- The work ------------------------------------------------------------------------------------------------

    /** One or more passes of the engine loop over a work. */
    protected function pass(array $mission, int $times = 1): array
    {
        $run = $this->store->list('run', $mission['workspace_id'], $mission['id'])[0];
        while ($times-- > 0) {
            $this->runner->tick($run['id']);
        }

        return $this->work($mission['id']);
    }

    /** The Agent handed back: its files are collected, then the work is closed and paid for. */
    protected function close(array $mission): array
    {
        $mission = $this->pass($mission);
        if (isset($mission['payload']['claude_outputs_after'])) {
            $mission['payload']['claude_outputs_after'] = time() - 1;
            $this->store->save($mission);
        }

        return $this->pass($mission);
    }

    /** As many passes as it takes, time going by between them. */
    protected function passUntil(\Closure $done, array $mission): array
    {
        for ($pass = 0; $pass < 10 && !$done($mission); $pass++) {
            $mission = $this->later($this->pass($mission));
        }
        self::assertTrue($done($mission), $mission['status'] . ' ' . ($mission['payload']['error'] ?? ''));

        return $mission;
    }

    protected function toTheEnd(array $mission): array
    {
        return $this->passUntil(fn (array $work): bool => $work['payload']['charged_credits'] !== null, $mission);
    }

    /** From the person's message to the Agent's answer. */
    protected function exchange(string $asked, string $answered, array $request = [], int $cents = 10): array
    {
        $mission = $this->pass($this->give($asked, $request));
        if ($this->claude->current()['status'] !== 'running') {
            // The first pass took the session over; the second one speaks.
            $mission = $this->pass($mission);
        }
        $this->claude->spend($cents);
        $this->claude->reply($answered);

        return $this->close($mission);
    }

    /** The person acts on a work, or someone else: message, pause, resume, cancel… */
    protected function gesture(
        array $mission,
        string $action,
        array $input = [],
        ?string $key = null,
        ?UserEntity $by = null,
    ): array {
        return $this->missions->command($this->work($mission['id']), $this->workspace, $by ?? $this->person, $action,
            $input, $key ?? 'gesture-' . bin2hex(random_bytes(6)));
    }

    /** The person's click on a card: allowed or refused. */
    protected function decide(array $operation, bool $allowed, string $reason = ''): void
    {
        $this->gateway->approve($operation, (string) $this->person->getId(), $operation['payload']['fingerprint'], $allowed, $reason);
    }

    /** The server stops the next time this action runs: nothing is written of how it ended. */
    protected function stopDuring(string $name): void
    {
        $this->broken[$name] = function () use ($name): never {
            unset($this->broken[$name]);
            $this->db->executeStatement(
                "UPDATE agent_work_record SET revision = revision + 1 WHERE kind = 'operation' AND status = 'executing'",
            );
            throw new \Error('the server stopped');
        };
    }

    /** Two minutes pass: what was sent and never confirmed may be sent again, and late files are there. */
    protected function later(array $mission): array
    {
        foreach ($this->store->list('provider_command', $mission['workspace_id'], $mission['id']) as $row) {
            if (isset($row['payload']['started_at'])) {
                $row['payload']['started_at'] -= 200;
                $this->store->save($row);
            }
        }

        return isset($mission['payload']['claude_outputs_after'])
            ? $this->mark($mission, ['claude_outputs_after' => time() - 1]) : $this->work($mission['id']);
    }

    public function mark(array $mission, array $fields): array
    {
        $mission['payload'] = $fields + $mission['payload'];

        return $this->store->save($mission);
    }

    /** The state of a work, and what went wrong with it when something did. */
    protected function assertState(string $status, array $mission): void
    {
        $said = array_map(
            static fn (array $event): string => $event['type'] . ' ' . json_encode($event['payload'], JSON_UNESCAPED_UNICODE),
            $this->store->events($mission['id']),
        );
        self::assertSame($status, $mission['status'], ($mission['payload']['error'] ?? '') . "\n" . implode("\n", $said));
    }

    protected function work(string $id): array
    {
        return $this->store->get($id, (string) $this->workspace->getId());
    }

    /** What the Agent asked of a work that awaits the person, oldest first. */
    protected function waiting(array $mission): array
    {
        return array_values(array_filter(
            array_reverse($this->store->list('operation', $mission['workspace_id'], $mission['id'])),
            static fn (array $operation): bool => in_array($operation['status'], ['waiting_answer', 'waiting_approval'], true),
        ));
    }

    // ---- What surrounds it --------------------------------------------------------------------------------------

    protected function profile(): array
    {
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Rends compte simplement.',
            'environment' => ['type' => 'anthropic_hosted'], 'capabilities' => ['images' => true],
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'cache_write_5m' => 1, 'cache_write_1h' => 1,
                'runtime_second' => 1, 'web_search' => 1, 'credits_per_usd' => 1100],
            'native_tools' => [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]]],
            'tools' => array_map(static fn (array $tool): array => array_diff_key($tool, ['read_only' => 1]) + [
                'parameters' => ['type' => 'object', 'properties' => ['what' => ['type' => 'string']]],
                'description' => $tool['label'],
            ] + $tool, self::ACTIONS)];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture',
            'fingerprint' => RuntimeProfile::combination('claude-opus-5-6', $profile)];

        return $profile;
    }

    /** Portia's own actions that need nothing else than the works and their files: handing a deliverable over. */
    private function realTools(): MissionTools
    {
        $tools = (new \ReflectionClass(MissionTools::class))->newInstanceWithoutConstructor();
        $parts = ['access' => $this->access, 'artifacts' => $this->artifacts, 'records' => $this->store];
        foreach ($parts + ['inputs' => $this->inputs, 'initiative' => null] as $part => $given) {
            (new \ReflectionProperty(MissionTools::class, $part))->setValue($tools, $given);
        }

        return $tools;
    }

    /**
     * Two actions of the workspace, a reading and a mail that asks first, beside the platform's own: a question to the
     * person, a deliverable handed over, a file of the Library opened.
     */
    private function tools(): MissionToolRegistryInterface
    {
        $real = $this->realTools();
        $own = [MissionTools::DELIVERABLE, MissionTools::OPEN];
        $definition = static fn (array $mission, string $name): array => match ($name) {
            MissionTools::ELICITATION => MissionTools::elicitation(),
            MissionTools::DELIVERABLE, MissionTools::OPEN => $real->definition($mission, $name),
            default => self::ACTIONS[$name],
        };
        $tools = $this->createMock(MissionToolRegistryInterface::class);
        $tools->method('validate')->willReturnCallback(
            static function (array $mission, string $name, array $arguments) use ($real, $own): void {
                if (in_array($name, $own, true)) {
                    $real->validate($mission, $name, $arguments);
                }
            },
        );
        $tools->method('definition')->willReturnCallback($definition);
        $tools->method('definitions')->willReturnCallback(static fn (array $mission): array => array_map(
            static fn (string $name): array => ['name' => $name, 'description' => $definition($mission, $name)['label'],
                'inputSchema' => ['type' => 'object', 'properties' => []]],
            [...array_keys(self::ACTIONS), MissionTools::DELIVERABLE,
                ...(MissionTools::hasSomeoneToAsk($mission) ? [MissionTools::ELICITATION] : [])],
        ));
        $tools->method('approvalContext')->willReturn([]);
        $tools->method('estimate')->willReturn(0.0);
        $tools->method('execute')->willReturnCallback(
            function (array $mission, string $name, array $arguments, string $operation = '') use ($real, $own): array {
                $this->carriedOut[] = [$name, $arguments];
                if (($this->broken[$name] ?? null) instanceof \Closure) {
                    ($this->broken[$name])();
                }
                if (isset($this->broken[$name])) {
                    throw $this->broken[$name];
                }

                return in_array($name, $own, true)
                    ? $real->execute($mission, $name, $arguments, $operation)
                    : ['output' => $name . ' : fait', 'credits' => (float) self::ACTIONS[$name]['credits']];
            },
        );

        return $tools;
    }
}
