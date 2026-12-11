<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\ValueObjects\AccessRole;
use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name as WorkspaceName;

/**
 * Fix #5: a step follows people — multi-holder position assignment (all vs one),
 * launcher access alerts (share project / reassign) when a holder lacks folder access,
 * and live reassignment of an active or blocked step.
 */
final class ProcessStepPeopleTest extends TestCase
{
    public function testPositionStepGoesToAllHoldersByDefaultAndToOneBalancedWhenConfigured(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $aminata = $this->user('Aminata', 'Touré', 'aminata@example.com');
        $workspace = $this->workspace($owner, [$koffi, $aminata]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);

        $store = $this->store();
        $store->create('agent_audience', (string) $workspace->getId(), (string) $owner->getId(), 'settings', [
            'positions' => [['id' => 'bd', 'name' => 'Business Developer', 'description' => '']],
            'members' => [
                (string) $koffi->getId() => ['bd'],
                (string) $aminata->getId() => ['bd'],
            ],
            'agents' => [],
        ]);
        $agents = new AgentDefinitions($store, new \AgentWork\Application\AgentComposition(new \AgentWork\Infrastructure\RuntimeProfile(), $store));

        $createdTasks = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(static function (WorkFolderTaskEntity $task) use (&$createdTasks, $tasks) {
            $createdTasks[(string) $task->getId()] = $task;

            return $tasks;
        });

        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $koffi, $aminata]);
        $assignees->method('canBeAssigned')->willReturn(true);

        $steps = new ProcessSteps(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
            null,
            $agents,
        );

        // 1. Default (all holders of @Business Developer): both Koffi and Aminata receive the task.
        $nodeAll = [
            'id' => 'qualify',
            'type' => 'task',
            'label' => 'Qualifier le prospect',
            'config' => ['who' => ['type' => 'position', 'id' => 'bd'], 'due_days' => 0],
        ];
        $run = ['id' => 'run-1', 'workspace_id' => (string) $workspace->getId(), 'payload' => ['name' => 'Prospect', 'steps' => []]];
        $startedAll = $steps->start($run, $nodeAll, $folder, $owner);

        self::assertSame([(string) $koffi->getId(), (string) $aminata->getId()], $startedAll['assignees'] ?? []);
        self::assertStringContainsString('Koffi', $startedAll['assignee_name']);
        self::assertStringContainsString('Aminata', $startedAll['assignee_name']);
        $taskAll = $createdTasks[$startedAll['task_id']];
        self::assertCount(2, $taskAll->getAssignees());

        // 2. Explicit setting assign = 'one' (also read from ProcessTags): assigns to one holder, balanced across steps.
        $read = ProcessTags::read("[Processus : Test]\n[Tâche : Appeler ; qui : @Business Developer ; attribution : un seul]");
        self::assertSame('one', $read['segments'][0]['step']['assign'] ?? null);

        $checked = ProcessTemplates::checked([
            'name' => 'Test',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                ['id' => 'call1', 'type' => 'task', 'label' => 'Appeler', 'config' => ['who' => ['type' => 'position', 'id' => 'bd'], 'assign' => 'one']],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'call1'], ['from' => 'call1', 'to' => 'end']],
        ]);
        self::assertSame('one', $checked['nodes'][1]['config']['assign'] ?? null);

        $nodeOne1 = [
            'id' => 'call1',
            'type' => 'task',
            'label' => 'Appeler 1',
            'config' => ['who' => ['type' => 'position', 'id' => 'bd'], 'assign' => 'one', 'due_days' => 0],
        ];
        $startedOne1 = $steps->start($run, $nodeOne1, $folder, $owner);
        self::assertSame([(string) $koffi->getId()], $startedOne1['assignees'] ?? [$startedOne1['assignee']]);
        self::assertCount(1, $createdTasks[$startedOne1['task_id']]->getAssignees());

        // Second step in the same run balances to Aminata rather than always picking the first holder.
        $run['payload']['steps']['call1'] = $startedOne1 + ['status' => 'done'];
        $nodeOne2 = [
            'id' => 'call2',
            'type' => 'task',
            'label' => 'Appeler 2',
            'config' => ['who' => ['type' => 'position', 'id' => 'bd'], 'assign' => 'one', 'due_days' => 0],
        ];
        $startedOne2 = $steps->start($run, $nodeOne2, $folder, $owner);
        self::assertSame((string) $aminata->getId(), $startedOne2['assignee']);
    }

    public function testHolderWithoutFolderAccessAlertsLauncherAndCanShareProjectToUnblock(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $mamadou = $this->user('Mamadou', 'Diallo', 'mamadou@example.com');
        $workspace = $this->workspace($owner, [$mamadou]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);

        $hasAccess = [(string) $owner->getId() => true, (string) $mamadou->getId() => false];
        $tasksById = [];
        $runs = $this->buildRuns($owner, $workspace, $folder, [$owner, $mamadou], [
            'positions' => [['id' => 'dir', 'name' => 'Direction', 'description' => '']],
            'members' => [(string) $mamadou->getId() => ['dir']],
            'agents' => [],
        ], $hasAccess, $tasksById, $templates, $grantCalls);

        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Validation Direction',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                ['id' => 'val', 'type' => 'task', 'label' => 'Valider le budget', 'config' => ['who' => ['type' => 'position', 'id' => 'dir'], 'due_days' => 0]],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'val'], ['from' => 'val', 'to' => 'end']],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('blocked', $run['status']);
        self::assertSame('no_folder_access', $run['payload']['steps']['val']['reason'] ?? null);
        self::assertSame([['id' => (string) $mamadou->getId(), 'name' => 'Mamadou Diallo']], $run['payload']['steps']['val']['missing_access'] ?? null);

        // Launcher got an actionable 'access' task in Mes tâches.
        $accessTaskId = (string) ($run['payload']['steps']['val']['access_task_id'] ?? '');
        self::assertNotSame('', $accessTaskId);
        $accessTask = $tasksById[$accessTaskId] ?? null;
        self::assertNotNull($accessTask);
        self::assertSame('access', $accessTask->getMetadata()['process_kind'] ?? null);
        self::assertSame((string) $owner->getId(), (string) $accessTask->getAssignee()?->getId());

        // Launcher clicks "Share project" from UI: grants Editor access, closes alert task, and unblocks step!
        $run = $runs->grantAccess($run, 'val', $owner, [(string) $mamadou->getId()]);

        self::assertCount(1, $grantCalls);
        self::assertSame((string) $mamadou->getId(), $grantCalls[0]['member']);
        self::assertSame(AccessRole::EDITOR, $grantCalls[0]['role']);
        self::assertSame(WorkFolderTaskStatus::DONE, $accessTask->getStatus());
        self::assertSame('active', $run['status']);
        self::assertSame('active', $run['payload']['steps']['val']['status']);
        self::assertSame((string) $mamadou->getId(), $run['payload']['steps']['val']['assignee']);
    }

    /** One click on the first alert shares the project with the holders of the later steps too (11/12). */
    public function testSharingOnceCoversTheHoldersOfTheStepsStillToCome(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $mamadou = $this->user('Mamadou', 'Diallo', 'mamadou@example.com');
        $awa = $this->user('Awa', 'Traore', 'awa@example.com');
        $workspace = $this->workspace($owner, [$mamadou, $awa]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);

        $hasAccess = [(string) $owner->getId() => true, (string) $mamadou->getId() => false, (string) $awa->getId() => false];
        $tasksById = [];
        $runs = $this->buildRuns($owner, $workspace, $folder, [$owner, $mamadou, $awa], [
            'positions' => [
                ['id' => 'dir', 'name' => 'Direction', 'description' => ''],
                ['id' => 'fin', 'name' => 'Finance', 'description' => ''],
            ],
            'members' => [(string) $mamadou->getId() => ['dir'], (string) $awa->getId() => ['fin']],
            'agents' => [],
        ], $hasAccess, $tasksById, $templates, $grantCalls);

        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Deux validations',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                ['id' => 'val', 'type' => 'task', 'label' => 'Valider le budget', 'config' => ['who' => ['type' => 'position', 'id' => 'dir'], 'due_days' => 0]],
                ['id' => 'pay', 'type' => 'task', 'label' => 'Payer', 'config' => ['who' => ['type' => 'position', 'id' => 'fin'], 'due_days' => 0]],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'val'], ['from' => 'val', 'to' => 'pay'], ['from' => 'pay', 'to' => 'end']],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);
        $alert = $tasksById[(string) $run['payload']['steps']['val']['access_task_id']];
        self::assertEqualsCanonicalizing(
            [(string) $mamadou->getId(), (string) $awa->getId()],
            array_column($alert->getMetadata()['process_missing_access'] ?? [], 'id'),
        );

        $runs->grantAccess($run, 'val', $owner, [(string) $mamadou->getId()]);

        self::assertEqualsCanonicalizing(
            [(string) $mamadou->getId(), (string) $awa->getId()],
            array_column($grantCalls, 'member'),
        );
    }

    public function testPartialAccessAlertsLauncherAndGrantAddsMissingHolderToActiveStep(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $aminata = $this->user('Aminata', 'Touré', 'aminata@example.com');
        $workspace = $this->workspace($owner, [$koffi, $aminata]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);

        $hasAccess = [(string) $owner->getId() => true, (string) $koffi->getId() => true, (string) $aminata->getId() => false];
        $tasksById = [];
        $runs = $this->buildRuns($owner, $workspace, $folder, [$owner, $koffi, $aminata], [
            'positions' => [['id' => 'bd', 'name' => 'Business Developer', 'description' => '']],
            'members' => [
                (string) $koffi->getId() => ['bd'],
                (string) $aminata->getId() => ['bd'],
            ],
            'agents' => [],
        ], $hasAccess, $tasksById, $templates, $grantCalls);

        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Prospection',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                ['id' => 'brief', 'type' => 'task', 'label' => 'Qualifier', 'config' => ['who' => ['type' => 'position', 'id' => 'bd'], 'due_days' => 0]],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'brief'], ['from' => 'brief', 'to' => 'end']],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);

        // Koffi got the step, AND Aminata was NOT silently skipped: launcher is alerted with an access task.
        self::assertSame('active', $run['status']);
        self::assertSame((string) $koffi->getId(), $run['payload']['steps']['brief']['assignee']);
        self::assertSame([['id' => (string) $aminata->getId(), 'name' => 'Aminata Touré']], $run['payload']['steps']['brief']['missing_access'] ?? null);
        $accessTaskId = (string) ($run['payload']['steps']['brief']['access_task_id'] ?? '');
        self::assertNotSame('', $accessTaskId);

        // Sharing project adds Aminata directly onto the active step's task and closes the alert task.
        $run = $runs->grantAccess($run, 'brief', $owner, [(string) $aminata->getId()]);
        self::assertSame(WorkFolderTaskStatus::DONE, $tasksById[$accessTaskId]->getStatus());
        self::assertSame([(string) $koffi->getId(), (string) $aminata->getId()], $run['payload']['steps']['brief']['assignees']);
        self::assertArrayNotHasKey('missing_access', $run['payload']['steps']['brief']);
        self::assertCount(2, $tasksById[$run['payload']['steps']['brief']['task_id']]->getAssignees());
    }

    public function testActiveOrBlockedStepCanBeReassignedAndTaskAssigneeChangeSyncsRun(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $aminata = $this->user('Aminata', 'Touré', 'aminata@example.com');
        $mamadou = $this->user('Mamadou', 'Diallo', 'mamadou@example.com');
        $workspace = $this->workspace($owner, [$koffi, $aminata, $mamadou]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Kora', $owner);

        $hasAccess = [
            (string) $owner->getId() => true,
            (string) $koffi->getId() => true,
            (string) $aminata->getId() => true,
            (string) $mamadou->getId() => false,
        ];
        $tasksById = [];
        $runs = $this->buildRuns($owner, $workspace, $folder, [$owner, $koffi, $aminata, $mamadou], [
            'positions' => [['id' => 'dir', 'name' => 'Direction', 'description' => '']],
            'members' => [(string) $mamadou->getId() => ['dir']],
            'agents' => [],
        ], $hasAccess, $tasksById, $templates, $grantCalls);

        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Reassign Flow',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                ['id' => 'step1', 'type' => 'task', 'label' => 'Valider', 'config' => ['who' => ['type' => 'position', 'id' => 'dir'], 'due_days' => 0]],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'step1'], ['from' => 'step1', 'to' => 'end']],
        ]);

        // 1. Blocked due to missing access -> reassign to Koffi unblocks the step and closes the access alert task.
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('blocked', $run['status']);
        $accessTaskId = (string) ($run['payload']['steps']['step1']['access_task_id'] ?? '');

        $run = $runs->reassign($run, 'step1', $owner, (string) $koffi->getId());
        self::assertSame('active', $run['status']);
        self::assertSame((string) $koffi->getId(), $run['payload']['steps']['step1']['assignee']);
        self::assertSame('Koffi Mensah', $run['payload']['steps']['step1']['assignee_name']);
        self::assertSame(WorkFolderTaskStatus::DONE, $tasksById[$accessTaskId]->getStatus());

        // 2. Active step reassigned from Koffi to Aminata via screen action.
        $run = $runs->reassign($run, 'step1', $owner, (string) $aminata->getId());
        self::assertSame((string) $aminata->getId(), $run['payload']['steps']['step1']['assignee']);
        self::assertSame([(string) $aminata->getId()], $run['payload']['steps']['step1']['assignees']);
        self::assertSame('Aminata Touré', $run['payload']['steps']['step1']['assignee_name']);
        $stepTask = $tasksById[$run['payload']['steps']['step1']['task_id']];
        self::assertSame((string) $aminata->getId(), (string) $stepTask->getAssignee()?->getId());

        // 3. Changing assignee directly on the task (task pane) syncs back into the process run!
        $stepTask->setAssignees([$koffi]);
        $runs->taskChanged($stepTask);
        $reloaded = $runs->get($run['id'], (string) $workspace->getId());
        self::assertSame((string) $koffi->getId(), $reloaded['payload']['steps']['step1']['assignee']);
        self::assertSame('Koffi Mensah', $reloaded['payload']['steps']['step1']['assignee_name']);
    }

    public function testGrantAccessRefreshesCandidatesOnActiveDesignateAndShareStepsWithoutMisassigningTask(): void
    {
        $owner = $this->user('Yves', 'Sieni', 'yves@example.com');
        $awa = $this->user('Awa', 'Koné', 'awa@example.com');
        $koffi = $this->user('Koffi', 'Mensah', 'koffi@example.com');
        $aminata = $this->user('Aminata', 'Touré', 'aminata@example.com');
        $workspace = $this->workspace($owner, [$awa, $koffi, $aminata]);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Maison Baobab', $owner);

        // Awa (Head of Growth) & Koffi (BD) can see the folder; Aminata (BD) lacks folder access initially.
        $hasAccess = [
            (string) $owner->getId() => true,
            (string) $awa->getId() => true,
            (string) $koffi->getId() => true,
            (string) $aminata->getId() => false,
        ];
        $tasksById = [];
        $runs = $this->buildRuns($owner, $workspace, $folder, [$owner, $awa, $koffi, $aminata], [
            'positions' => [
                ['id' => 'hog', 'name' => 'Head of Growth', 'description' => ''],
                ['id' => 'bd', 'name' => 'Business Developer', 'description' => ''],
            ],
            'members' => [
                (string) $awa->getId() => ['hog'],
                (string) $koffi->getId() => ['bd'],
                (string) $aminata->getId() => ['bd'],
            ],
            'agents' => [],
        ], $hasAccess, $tasksById, $templates, $grantCalls);

        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Nouveau prospect',
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []],
                [
                    'id' => 'pick_bd',
                    'type' => 'designate',
                    'label' => 'Désigner le Business Developer',
                    'config' => [
                        'who' => ['type' => 'position', 'id' => 'hog'],
                        'among' => [['type' => 'position', 'id' => 'bd']],
                        'becomes' => 'Commercial',
                        'due_days' => 0,
                    ],
                ],
                ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => []],
            ],
            'edges' => [['from' => 'start', 'to' => 'pick_bd'], ['from' => 'pick_bd', 'to' => 'end']],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);

        // Step is active for Awa, initially only Koffi is in candidates, AND Aminata is flagged in missing_access.
        self::assertSame('active', $run['status']);
        self::assertSame([(string) $awa->getId()], $run['payload']['steps']['pick_bd']['assignees']);
        self::assertSame([(string) $koffi->getId()], array_column($run['payload']['steps']['pick_bd']['candidates'] ?? [], 'id'));
        self::assertSame(
            [['id' => (string) $aminata->getId(), 'name' => 'Aminata Touré']],
            $run['payload']['steps']['pick_bd']['missing_access'] ?? null,
        );

        // Launcher shares the project with Aminata -> candidates refresh in BOTH run payload AND task metadata,
        // while Awa stays the sole assignee of the designate task (Aminata is NOT wrongly assigned to it).
        $run = $runs->grantAccess($run, 'pick_bd', $owner, [(string) $aminata->getId()]);
        $candidateIds = array_column($run['payload']['steps']['pick_bd']['candidates'] ?? [], 'id');
        self::assertContains((string) $koffi->getId(), $candidateIds);
        self::assertContains((string) $aminata->getId(), $candidateIds);
        self::assertSame([(string) $awa->getId()], $run['payload']['steps']['pick_bd']['assignees']);

        $task = $tasksById[$run['payload']['steps']['pick_bd']['task_id']];
        self::assertSame([(string) $awa->getId()], array_map(static fn (UserEntity $u): string => (string) $u->getId(), $task->getAssignees()));
        self::assertContains((string) $aminata->getId(), array_column((array) ($task->getMetadata()['process_candidates'] ?? []), 'id'));

        // Awa can immediately designate Aminata without any error!
        $run = $runs->designate($run, 'pick_bd', $awa, (string) $aminata->getId(), '');
        self::assertSame('done', $run['status']);
        self::assertSame((string) $aminata->getId(), $run['payload']['roles']['commercial'] ?? null);
    }

    /**
     * @param list<UserEntity> $members
     * @param array<string, bool> $hasAccess
     * @param array<string, WorkFolderTaskEntity> $tasksById
     * @param list<array{member: string, role: AccessRole}> $grantCalls
     */
    private function buildRuns(
        UserEntity $owner,
        WorkspaceEntity $workspace,
        WorkFolderEntity $folder,
        array $members,
        array $audienceSettings,
        array &$hasAccess,
        array &$tasksById,
        ?ProcessTemplates &$templates,
        ?array &$grantCalls,
    ): ProcessRuns {
        $grantCalls = [];
        $store = $this->store();
        $templates = new ProcessTemplates($store);
        $byId = [];
        foreach ($members as $member) {
            $byId[(string) $member->getId()] = $member;
        }

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturnCallback(static fn (Id $id): UserEntity => $byId[(string) $id]);

        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);

        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(static function (WorkFolderTaskEntity $task) use (&$tasksById, $tasks) {
            $tasksById[(string) $task->getId()] = $task;

            return $tasks;
        });
        $tasks->method('ofId')->willReturnCallback(static function (Id $id) use (&$tasksById): WorkFolderTaskEntity {
            $key = (string) $id;
            if (!isset($tasksById[$key])) {
                throw new \RuntimeException('task not found');
            }

            return $tasksById[$key];
        });

        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturnCallback(static function () use ($members, &$hasAccess): array {
            return array_values(array_filter($members, static fn (UserEntity $u): bool => $hasAccess[(string) $u->getId()] ?? false));
        });
        $assignees->method('canBeAssigned')->willReturnCallback(static fn (UserEntity $u): bool => $hasAccess[(string) $u->getId()] ?? false);
        $assignees->method('resolve')->willReturnCallback(static function (mixed $id) use ($byId, &$hasAccess): UserEntity {
            $key = (string) $id;
            if (!isset($byId[$key]) || !($hasAccess[$key] ?? false)) {
                throw new \Presentation\Validation\ValidationException('Cannot assign', 'person');
            }

            return $byId[$key];
        });

        $store->create('agent_audience', (string) $workspace->getId(), (string) $owner->getId(), 'settings', $audienceSettings);
        $agents = new AgentDefinitions($store, new \AgentWork\Application\AgentComposition(new \AgentWork\Infrastructure\RuntimeProfile(), $store));

        $steps = new class(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
            null,
            $agents,
            $hasAccess,
            $grantCalls,
        ) extends ProcessSteps {
            /** @var array<string, bool> */
            private array $hasAccess;
            /** @var list<array{member: string, role: AccessRole}> */
            private array $grantCalls;

            public function __construct(
                WorkFolderTaskRepositoryInterface $tasks,
                LibraryItemRepositoryInterface $documents,
                TaskAssignee $assignees,
                TaskNotices $notices,
                MissionStore $store,
                EntityManagerInterface $em,
                mixed $missions,
                AgentDefinitions $agents,
                array &$hasAccess,
                array &$grantCalls,
            ) {
                parent::__construct($tasks, $documents, $assignees, $notices, $store, $em, $missions, $agents);
                $this->hasAccess = &$hasAccess;
                $this->grantCalls = &$grantCalls;
            }

            public function grantFolderAccess(UserEntity $actor, WorkFolderEntity $folder, UserEntity $member): void
            {
                $this->hasAccess[(string) $member->getId()] = true;
                $this->grantCalls[] = ['member' => (string) $member->getId(), 'role' => AccessRole::EDITOR];
            }
        };

        return new ProcessRuns(
            $store,
            $templates,
            $steps,
            $folders,
            $this->createMock(WorkFolderService::class),
            $users,
            $tasks,
        );
    }

    private function store(): MissionStore
    {
        $conn = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new \Doctrine\DBAL\Schema\Schema();
        \AgentWork\Infrastructure\Persistence\AgentWorkSchema::addTo($schema);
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
