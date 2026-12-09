<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\AgentComposition;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionTools;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Presentation\Services\UtilityModelJson;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name as WorkspaceName;

/**
 * Fix #6: an Agent step's work belongs to the step owner (responsable de l'étape), not the launcher,
 * and its questions and approval requests go to the person(s) carrying the step.
 */
final class ProcessAgentOwnerTest extends TestCase
{
    public function testAgentStepWithExplicitWhoRunsForStepOwnerAndRoutesQuestionsAndApprovalsToThem(): void
    {
        $awa = $this->user('Awa', 'Koné', 'awa@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $workspace = $this->workspace($awa, [$koffi]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Atelier Kora', $awa);

        // 1. Tags & template preserve explicit `who` on an Agent block.
        $read = ProcessTags::read("[Processus : Test]\n[Désigner : Lead ; qui : @lanceur ; parmi : @Koffi Mensah ; devient : @lead reco]\n[Agent : Analyser le marché ; agent : @Analyste marché ; qui : @lead reco ; consigne : « Fais l'analyse »]");
        $store = $this->store();
        $agents = new AgentDefinitions($store, new AgentComposition(new RuntimeProfile(), $store));
        $drafts = (new \ReflectionClass(ProcessDrafts::class))->newInstanceWithoutConstructor();
        $shaped = $drafts->shape(
            ['name' => 'Test', 'steps' => array_column($read['segments'], 'step')],
            [],
            [['id' => 'agent-1', 'name' => 'Analyste marché']],
            [['id' => (string) $koffi->getId(), 'name' => 'Koffi Mensah']],
        );
        $checked = ProcessTemplates::checked($shaped);
        $agentNode = array_values(array_filter($checked['nodes'], static fn (array $n): bool => $n['type'] === 'agent'))[0];
        self::assertSame(['type' => 'role', 'id' => 'lead reco'], $agentNode['config']['who'] ?? null);

        // 2. Starting the Agent step creates the mission for Koffi (step owner), NOT Awa (launcher).
        $createdBy = null;
        $missionId = 'mission-koffi-1';

        $usersById = [(string) $awa->getId() => $awa, (string) $koffi->getId() => $koffi];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(static fn (string $class, Id $id): ?UserEntity => $class === UserEntity::class ? ($usersById[(string) $id] ?? null) : null);

        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$awa, $koffi]);
        $assignees->method('canBeAssigned')->willReturn(true);

        $givenTasks = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(static function (WorkFolderTaskEntity $task) use (&$givenTasks, $tasks) {
            $givenTasks[(string) $task->getId()] = $task;

            return $tasks;
        });
        $tasks->method('ofId')->willReturnCallback(static fn (Id $id): WorkFolderTaskEntity => $givenTasks[(string) $id]);

        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(static fn ($person, callable $line): string => $line());

        $steps = new class(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $notices,
            $store,
            $em,
            null,
            $agents,
            $createdBy,
            $missionId,
        ) extends ProcessSteps {
            private mixed $createdBy;

            public function __construct(
                WorkFolderTaskRepositoryInterface $tasks,
                LibraryItemRepositoryInterface $documents,
                TaskAssignee $assignees,
                TaskNotices $notices,
                MissionStore $store,
                EntityManagerInterface $em,
                mixed $missions,
                AgentDefinitions $agents,
                mixed &$createdBy,
                private string $missionId,
            ) {
                parent::__construct($tasks, $documents, $assignees, $notices, $store, $em, $missions, $agents);
                $this->createdBy = &$createdBy;
            }

            protected function createAgentMission(WorkspaceEntity $workspace, UserEntity $owner, array $input, string $key): array
            {
                $this->createdBy = $owner;

                return ['id' => $this->missionId];
            }
        };

        $run = [
            'id' => 'run-1',
            'workspace_id' => (string) $workspace->getId(),
            'payload' => [
                'name' => 'Nouveau prospect',
                'folder_id' => (string) $folder->getId(),
                'roles' => ['lead reco' => (string) $koffi->getId()],
                'nodes' => ['a1' => $agentNode],
                'edges' => [],
                'steps' => ['a1' => ['status' => 'active', 'count' => 1]],
            ],
        ];

        $started = $steps->start($run, ['id' => 'a1'] + $agentNode, $folder, $awa);

        self::assertSame($koffi, $createdBy, 'Mission must belong to the step owner Koffi, not launcher Awa');
        self::assertSame((string) $koffi->getId(), $started['owner_id'] ?? null);
        self::assertSame((string) $koffi->getId(), $started['assignee'] ?? null);
        self::assertSame('Koffi Mensah', $started['assignee_name'] ?? null);

        // 3. Questions and approval requests from this Agent go to Koffi (step owner), NOT Awa (launcher).
        $ws = (string) $workspace->getId();
        $mission = $store->create('mission', $ws, (string) $koffi->getId(), 'process:run-1:a1:1', [
            'created_by_trigger' => 'process', 'sources' => [], 'collaborators' => [], 'context_revoked' => false,
            'configuration' => ['agent_label' => 'Analyste marché', 'unattended' => true, 'connections' => [],
                'profile' => ['tools' => ['composio__hubspot_create_contact' => ['label' => 'HubSpot · HUBSPOT_CREATE_CONTACT']]]],
        ], status: 'waiting_user');
        $store->create('operation', $ws, (string) $koffi->getId(), $mission['id'] . ':ask', [
            'name' => MissionTools::ELICITATION, 'fingerprint' => 'fp-q', 'arguments' => [
                'question' => 'Quel secteur cibler ?', 'options' => ['Mode', 'Tech'],
            ],
        ], $mission['id'], 'waiting_answer');
        $store->create('operation', $ws, (string) $koffi->getId(), $mission['id'] . ':approve', [
            'name' => 'composio__hubspot_create_contact', 'fingerprint' => 'fp-a', 'approved_by' => null,
            'arguments' => ['firstname' => 'Atelier'],
        ], $mission['id'], 'waiting_approval');

        $run['payload']['steps']['a1'] = ['mission_id' => $mission['id'], 'status' => 'active'] + $started;
        $asking = $steps->agentQuestions($run, $folder, $awa);

        self::assertSame(['a1'], $asking);
        self::assertCount(2, $givenTasks);
        foreach ($givenTasks as $task) {
            self::assertSame($koffi, $task->getAssignee(), 'Agent question/approval task must go to step owner Koffi, not launcher Awa');
        }
    }

    public function testAgentStepWithoutExplicitWhoInheritsOwnerFromAdjacentWorkflowRole(): void
    {
        $awa = $this->user('Awa', 'Koné', 'awa@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $aminata = $this->user('Aminata', 'Touré', 'aminata@example.com');
        $workspace = $this->workspace($awa, [$koffi, $aminata]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Atelier Kora', $awa);
        $store = $this->store();
        $store->create('agent_audience', (string) $workspace->getId(), (string) $awa->getId(), 'settings', [
            'positions' => [['id' => 'bd', 'name' => 'Business Developer', 'description' => '']],
            'members' => [(string) $koffi->getId() => ['bd'], (string) $aminata->getId() => ['bd']],
            'agents' => [],
        ]);
        $agents = new AgentDefinitions($store, new AgentComposition(new RuntimeProfile(), $store));

        $createdOwners = [];

        $usersById = [(string) $awa->getId() => $awa, (string) $koffi->getId() => $koffi, (string) $aminata->getId() => $aminata];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(static fn (string $class, Id $id): ?UserEntity => $class === UserEntity::class ? ($usersById[(string) $id] ?? null) : null);

        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$awa, $koffi, $aminata]);
        $assignees->method('canBeAssigned')->willReturn(true);

        $steps = new class(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $this->createMock(TaskNotices::class),
            $store,
            $em,
            null,
            $agents,
            $createdOwners,
        ) extends ProcessSteps {
            /** @var list<UserEntity> */
            private array $createdOwners;

            public function __construct(
                WorkFolderTaskRepositoryInterface $tasks,
                LibraryItemRepositoryInterface $documents,
                TaskAssignee $assignees,
                TaskNotices $notices,
                MissionStore $store,
                EntityManagerInterface $em,
                mixed $missions,
                AgentDefinitions $agents,
                array &$createdOwners,
            ) {
                parent::__construct($tasks, $documents, $assignees, $notices, $store, $em, $missions, $agents);
                $this->createdOwners = &$createdOwners;
            }

            protected function createAgentMission(WorkspaceEntity $workspace, UserEntity $owner, array $input, string $key): array
            {
                $this->createdOwners[] = $owner;

                return ['id' => 'm-' . count($this->createdOwners)];
            }
        };

        // Case A: preceding human step was assigned to Koffi -> Agent belongs to Koffi.
        $nodeAgent = ['id' => 'a27', 'type' => 'agent', 'label' => 'Analyser le marché', 'config' => ['agent_id' => 'ag', 'prompt' => 'Analyse', 'credit_cap' => null]];
        $runA = [
            'id' => 'run-a', 'workspace_id' => (string) $workspace->getId(),
            'payload' => [
                'name' => 'Prospect', 'folder_id' => (string) $folder->getId(), 'roles' => [],
                'nodes' => [
                    't26' => ['id' => 't26', 'type' => 'task', 'label' => 'Angle', 'config' => ['who' => ['type' => 'role', 'id' => 'lead reco']]],
                    'a27' => $nodeAgent,
                ],
                'edges' => [['from' => 't26', 'to' => 'a27', 'port' => 'next']],
                'steps' => [
                    't26' => ['status' => 'done', 'assignee' => (string) $koffi->getId(), 'assignees' => [(string) $koffi->getId()]],
                    'a27' => ['status' => 'active', 'count' => 1],
                ],
            ],
        ];
        $startedA = $steps->start($runA, $nodeAgent, $folder, $awa);
        self::assertSame($koffi, $createdOwners[0]);
        self::assertSame((string) $koffi->getId(), $startedA['assignee']);

        // Case B: preceding step is Designate (@lead reco -> Koffi) -> Agent belongs to designated @lead reco (Koffi), not designator (Awa).
        $runB = [
            'id' => 'run-b', 'workspace_id' => (string) $workspace->getId(),
            'payload' => [
                'name' => 'Prospect', 'folder_id' => (string) $folder->getId(),
                'roles' => ['lead reco' => (string) $koffi->getId()],
                'nodes' => [
                    'd23' => ['id' => 'd23', 'type' => 'designate', 'label' => 'Désigner', 'config' => ['who' => ['type' => 'launcher'], 'becomes' => 'lead reco']],
                    'a24' => $nodeAgent,
                ],
                'edges' => [['from' => 'd23', 'to' => 'a24', 'port' => 'next']],
                'steps' => [
                    'd23' => ['status' => 'done', 'assignee' => (string) $awa->getId()],
                    'a24' => ['status' => 'active', 'count' => 1],
                ],
            ],
        ];
        $startedB = $steps->start($runB, ['id' => 'a24'] + $nodeAgent, $folder, $awa);
        self::assertSame($koffi, $createdOwners[1]);
        self::assertSame((string) $koffi->getId(), $startedB['assignee']);

        // Case C: no preceding human step (Start -> Dossier -> Agent -> Task @BD) -> inherits following step's @BD holders.
        $runC = [
            'id' => 'run-c', 'workspace_id' => (string) $workspace->getId(),
            'payload' => [
                'name' => 'Prospect', 'folder_id' => (string) $folder->getId(), 'roles' => [],
                'nodes' => [
                    'f2' => ['id' => 'f2', 'type' => 'folder', 'label' => 'Dossier', 'config' => []],
                    'a4' => ['id' => 'a4'] + $nodeAgent,
                    't5' => ['id' => 't5', 'type' => 'task', 'label' => 'Qualifier', 'config' => ['who' => ['type' => 'position', 'id' => 'bd']]],
                ],
                'edges' => [['from' => 'f2', 'to' => 'a4', 'port' => 'next'], ['from' => 'a4', 'to' => 't5', 'port' => 'next']],
                'steps' => ['f2' => ['status' => 'done'], 'a4' => ['status' => 'active', 'count' => 1]],
            ],
        ];
        $startedC = $steps->start($runC, ['id' => 'a4'] + $nodeAgent, $folder, $awa);
        self::assertSame($koffi, $createdOwners[2]);
        self::assertSame([(string) $koffi->getId(), (string) $aminata->getId()], $startedC['assignees']);
    }

    public function testWaitsForExcludesAutonomouslyWorkingAgentStepUntilAsking(): void
    {
        $working = [
            'status' => 'active',
            'payload' => [
                'nodes' => ['a1' => ['id' => 'a1', 'type' => 'agent', 'label' => 'Lire le brief']],
                'steps' => ['a1' => ['status' => 'active', 'assignee' => 'yves']],
            ],
        ];
        self::assertFalse(\Presentation\Services\ProcessRuns::waitsFor($working, 'yves'));

        $asking = [
            'status' => 'active',
            'payload' => [
                'nodes' => ['a1' => ['id' => 'a1', 'type' => 'agent', 'label' => 'Lire le brief']],
                'steps' => ['a1' => ['status' => 'active', 'asking' => true, 'assignee' => 'yves']],
            ],
        ];
        self::assertTrue(\Presentation\Services\ProcessRuns::waitsFor($asking, 'yves'));
    }

    private function store(): MissionStore
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($conn->getDatabasePlatform()) as $sql) {
            $conn->executeStatement($sql);
        }

        return new MissionStore($conn);
    }

    private function user(string $first, string $last, string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName($first), new LastName($last));
    }

    /** @param list<UserEntity> $members */
    private function workspace(UserEntity $owner, array $members): WorkspaceEntity
    {
        $workspace = new WorkspaceEntity($owner, new WorkspaceName("L'Agence X"));
        foreach ($members as $member) {
            $workspace->addUser($member);
        }

        return $workspace;
    }
}
