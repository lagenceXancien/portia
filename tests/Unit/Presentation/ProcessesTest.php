<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Presentation\Validation\ValidationException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Trou n°13: a process drawn, checked, launched, and moved along its arrows. */
final class ProcessesTest extends TestCase
{
    public function testARefusalLoopsBackAndAnApprovalReachesTheEnd(): void
    {
        $outcomes = ['task' => ['next', 'next'], 'approval' => ['no', 'yes']];
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$outcomes): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'end' => 'end',
                default => array_shift($outcomes[$node['type']]),
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('done', $run['status']);
        self::assertSame(2, $run['payload']['steps']['brief']['count']);
        self::assertSame(
            ['start:next', 'brief:next', 'check:no', 'brief:next', 'check:yes', 'end:end'],
            array_map(static fn (array $entry): string => $entry['node'] . ':' . $entry['port'], $run['payload']['history']),
        );
    }

    /** Lot 6 (09/11): the list says on how many folders a process runs now, and when it was last launched. */
    public function testTheListCountsTheFoldersAProcessRunsOnAndItsLastLaunch(): void
    {
        $run = static fn (string $process, string $folder, string $status, int $at): array => [
            'status' => $status, 'created_at' => $at, 'payload' => ['process_id' => $process, 'folder_id' => $folder],
        ];

        self::assertSame(
            ['p1' => ['running' => 2, 'last_run_at' => 300, 'for_me' => 0], 'p2' => ['running' => 0, 'last_run_at' => 50, 'for_me' => 0]],
            ProcessRuns::countRuns([
                $run('p1', 'a', 'active', 100),
                $run('p1', 'a', 'blocked', 300),
                $run('p1', 'b', 'active', 200),
                $run('p1', 'c', 'done', 250),
                $run('p2', 'a', 'stopped', 50),
                ['status' => 'active', 'created_at' => 10, 'payload' => []],
            ]),
        );
    }

    /** « Ce qui m'attend » (lot 4, 16/11): the steps under way of active runs given to me, alone or among others. */
    public function testTheListCountsTheStepsUnderWayThatWaitForMe(): void
    {
        $run = static fn (string $status, array $steps): array => [
            'status' => $status, 'created_at' => 1, 'payload' => ['process_id' => 'p1', 'folder_id' => 'a', 'steps' => $steps],
        ];

        self::assertSame(2, ProcessRuns::countRuns([
            $run('active', ['v' => ['status' => 'active', 'assignee' => 'me'], 't' => ['status' => 'done', 'assignee' => 'me']]),
            $run('active', ['v' => ['status' => 'active', 'assignee' => 'bob', 'assignees' => ['bob', 'me']], 'w' => ['status' => 'active', 'assignee' => 'bob']]),
            $run('blocked', ['v' => ['status' => 'active', 'assignee' => 'me']]),
        ], 'me')['p1']['for_me']);
    }

    /** « Reminder on … » (lot 4, 16/11): the next reminder of a step, from its start or its last reminder. */
    public function testTheNextReminderFollowsTheRhythmThenStops(): void
    {
        $run = ['payload' => []];
        $node = ['config' => ['remind_plan' => [2, 5]]];

        self::assertSame(1000 + 2 * 86400, ProcessSteps::nextReminder($run, $node, ['started_at' => 1000]));
        self::assertSame(9000 + 5 * 86400, ProcessSteps::nextReminder($run, $node, ['started_at' => 1000, 'reminded_at' => 9000, 'reminders' => 1]));
        self::assertNull(ProcessSteps::nextReminder($run, $node, ['started_at' => 1000, 'reminders' => 2]));
        self::assertNull(ProcessSteps::nextReminder($run, ['config' => []], ['started_at' => 1000]));
    }

    /** Lot 5 (09/11): the draft is kept unchecked; runs use the version published until « Publish ». */
    public function testRunsUseThePublishedVersionWhileTheDraftIsKept(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'end' ? 'end' : 'next');
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $userId = (string) $owner->getId();

        // Never published: listed for whoever draws it, never launched.
        $draft = $templates->saveDraft($workspaceId, $userId, ['name' => 'Brouillon', 'nodes' => [['id' => 'start', 'type' => 'start']]]);
        self::assertFalse($draft['published']);
        self::assertSame([], $templates->all($workspaceId));
        self::assertSame(['Brouillon'], array_column($templates->all($workspaceId, true), 'name'));
        try {
            $runs->launch($draft['id'], $folder, $owner);
            self::fail('A process never published was launched.');
        } catch (\Presentation\Validation\ValidationException) {
        }

        // Published, then drawn again: the run takes the published blocks; the draft waits beside them.
        $published = $templates->save($workspaceId, $userId, ['id' => $draft['id']] + self::drawing());
        self::assertTrue($published['published']);
        self::assertArrayNotHasKey('draft', $published);
        $edited = $templates->saveDraft($workspaceId, $userId, ['id' => $draft['id'], 'name' => 'Brief v2', 'nodes' => 'not a list']);
        self::assertSame('Brief', $edited['name']);
        self::assertSame(['name' => 'Brief v2', 'nodes' => []], array_intersect_key($edited['draft'], ['name' => 1, 'nodes' => 1]));
        self::assertArrayNotHasKey('draft', $templates->all($workspaceId)[0]);

        $run = $runs->launch($draft['id'], $folder, $owner);
        self::assertSame('Brief', $run['payload']['name']);
        self::assertArrayHasKey('check', $run['payload']['steps']);
    }

    /** 09/11, seen on the recette: the cron never closes a run still being launched; the launch holds it, then lets it go. */
    public function testTheCronLeavesARunStillBeingLaunched(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);

        $starting = $store->create(ProcessRuns::KIND, 'ws', 'me', 'starting', ['steps' => []], 'folder', 'active');
        self::assertSame('active', $runs->advance($starting)['status']);
        self::assertSame(1, (int) $store->get($starting['id'])['revision']);

        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['status']);
        self::assertNotNull($store->claim($run['id']), 'The launch let the run go.');
    }

    /** Recette 08/12: the approval and the minute's pass moved one run together; the Outlook draft was made twice. */
    public function testARunMovedByAnotherIsNotMovedAgain(): void
    {
        $waiting = true;
        $acted = 0;
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$waiting): ?string {
            return match ($node['type']) { 'start' => 'next', 'end' => 'end', 'approval' => 'yes', default => $waiting ? null : 'next' };
        });
        $steps->method('start')->willReturnCallback(static function () use (&$acted): array { ++$acted; return []; });
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $read = $runs->launch($process['id'], $folder, $owner);
        $before = $acted;

        $waiting = false;
        $runs->advance($store->get($read['id']));
        $moved = $acted;
        self::assertGreaterThan($before, $moved);
        try {
            $runs->advance($read);
            self::fail('A run read before the other mover saved it was moved again.');
        } catch (\AgentWork\Domain\MissionException $refused) {
            self::assertSame('concurrent_update_retry', $refused->reason);
        }
        self::assertSame($moved, $acted);
        self::assertNotNull($store->claim($read['id']), 'The run was let go.');
    }

    /** Recette 11/12: a project deleted for good left its run failing each minute; the run stops instead. */
    public function testARunWhoseProjectIsGoneStops(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner);
        $gone = $this->createMock(\WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface::class);
        $gone->method('ofId')->willThrowException(new \WorkFolder\Domain\Exceptions\WorkFolderNotFoundException($folder->getId()));
        (new \ReflectionProperty($runs, 'folders'))->setValue($runs, $gone);

        $run = $runs->advance($run);

        self::assertSame('cancelled', $run['status']);
        self::assertSame('stopped', $run['payload']['steps']['brief']['status']);
    }

    /** Recette 13/12: the account holding a step was deleted; the step named it for ever. It goes back to the launcher. */
    public function testAStepWhoseHolderIsGoneGoesBackToTheLauncher(): void
    {
        $given = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturnCallback(function () use (&$given) {
            $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
            $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
            // An erased account stays on the task as an empty shell (« Erased User »): the task is not left without a holder.
            $erased = $this->createMock(\User\Domain\Entities\UserEntity::class);
            $erased->method('getErasedAt')->willReturn(new \DateTimeImmutable());
            $task->method('getAssignees')->willReturn([$erased]);
            $task->method('setAssignees')->willReturnCallback(static function (array $people) use (&$given, $task) {
                $given = $people;

                return $task;
            });

            return $task;
        });
        [$runs, $templates, $folder, $owner, $steps] = $this->engine($tasks);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $steps->method('start')->willReturnCallback(static fn (array $run, array $node): array => $node['type'] === 'task'
            ? ['task_id' => '00000000-0000-0000-0000-0000000000aa', 'assignee' => '00000000-0000-0000-0000-0000000000bb', 'assignee_name' => 'Adjoua Kouassi']
            : []);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame([$owner], $given);
        self::assertSame((string) $owner->getId(), $run['payload']['steps']['brief']['assignee']);
        self::assertStringNotContainsString('Adjoua', (string) $run['payload']['steps']['brief']['assignee_name']);
    }

    /** 09/11: a run stopped by hand stops its steps under way and closes their tasks, not the done ones. */
    public function testStoppingARunClosesTheTasksOfItsStepsUnderWay(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $steps->method('start')->willReturnCallback(static fn (array $run, array $node): array => $node['type'] === 'task' ? ['task_id' => '00000000-0000-0000-0000-0000000000aa'] : []);
        $closed = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturnCallback(function (Id $taskId) use (&$closed) {
            $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
            $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
            $task->method('setStatus')->willReturnCallback(static function (WorkFolderTaskStatus $status) use (&$closed, $taskId, $task) {
                $closed[(string) $taskId] = $status;

                return $task;
            });

            return $task;
        });
        (new \ReflectionProperty($runs, 'tasks'))->setValue($runs, $tasks);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['brief']['status']);

        $run = $runs->cancel($run);

        self::assertSame('cancelled', $run['status']);
        self::assertSame('stopped', $run['payload']['steps']['brief']['status']);
        self::assertSame('done', $run['payload']['steps']['start']['status']);
        self::assertSame([], array_diff(array_keys($closed), ['00000000-0000-0000-0000-0000000000aa']));
        self::assertSame(WorkFolderTaskStatus::CANCELLED, $closed['00000000-0000-0000-0000-0000000000aa'] ?? null);
    }

    public function testAProjectInTheTrashPausesItsRunWhichOnlyAHandResumes(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $briefDone = false;
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$briefDone): ?string {
            return $node['type'] === 'start' || ($node['type'] === 'task' && $briefDone) ? 'next' : null;
        });
        // The brief has an Agent at work: the pause stops it, the resume starts its step again.
        $started = 0;
        $steps->method('start')->willReturnCallback(static function (array $run, array $node) use (&$started): array {
            return $node['id'] === 'brief' ? ['mission_id' => 'mission-' . ++$started] : [];
        });
        $steps->expects(self::once())->method('stopMission')->with(self::anything(), 'mission-1')->willReturn(true);
        $steps->method('localized')->willReturn('');
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertCount(1, $runs->liveUnder($folder));
        // Only an Agent at work right now counts as one the pause would stop.
        $steps->method('agentAtWork')->willReturnOnConsecutiveCalls(true, false);
        self::assertSame(1, $runs->agentsAtWork($runs->liveUnder($folder), $folder));
        self::assertSame(0, $runs->agentsAtWork($runs->liveUnder($folder), $folder));

        self::assertSame([$run['id']], $runs->pauseUnder($folder, $owner));
        $run = $runs->get($run['id'], $run['workspace_id']);
        self::assertSame('paused', $run['status']);
        self::assertNotNull($runs->view($run)['paused_at']);
        self::assertSame([], $runs->liveUnder($folder));

        self::assertTrue($run['payload']['steps']['brief']['stopped_by_pause']);

        // A paused run does not move, whoever asks.
        $run = $runs->advance($run);
        self::assertSame('mission-1', $run['payload']['steps']['brief']['mission_id']);

        $run = $runs->resume($run, $owner);
        self::assertSame('active', $run['status']);
        self::assertNull($runs->view($run)['paused_at']);
        self::assertSame('mission-2', $run['payload']['steps']['brief']['mission_id']);
        self::assertArrayNotHasKey('stopped_by_pause', $run['payload']['steps']['brief']);

        $briefDone = true;
        $run = $runs->advance($run);
        self::assertSame('done', $run['payload']['steps']['brief']['status']);
        self::assertSame('active', $run['payload']['steps']['check']['status']);
    }

    public function testAStepNoOneCanTakeStopsTheRunAndTellsTheLauncher(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $steps->method('start')->willReturnCallback(static function (array $run, array $node): array {
            if ($node['type'] === 'task') {
                throw new RuntimeException('no_one');
            }

            return [];
        });
        $steps->expects(self::once())->method('tell');
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('blocked', $run['status']);
        self::assertSame('no_one', $run['payload']['steps']['brief']['reason']);
    }

    public function testADrawingThatCannotRunIsRefused(): void
    {
        $loop = self::drawing();
        $loop['edges'][] = ['from' => 'brief', 'to' => 'brief2'];
        $loop['edges'][] = ['from' => 'brief2', 'to' => 'brief'];
        $loop['nodes'][] = self::node('brief2', 'task');
        $unreached = self::drawing();
        $unreached['nodes'][] = self::node('lost', 'notify', ['who' => ['type' => 'launcher'], 'message' => 'Hi']);
        $nobody = self::drawing();
        $nobody['nodes'][1]['config'] = [];
        $twoStarts = self::drawing();
        $twoStarts['nodes'][] = self::node('start2', 'start');

        foreach (['loop' => $loop, 'unreached' => $unreached, 'nobody' => $nobody, 'two starts' => $twoStarts] as $case => $drawing) {
            try {
                ProcessTemplates::checked($drawing);
                self::fail($case . ' should be refused');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(4, ProcessTemplates::checked(self::drawing())['nodes']);
    }

    /** Every block a person handles keeps its consigne (essai 16/12); a block nobody handles keeps none. */
    public function testEveryBlockAPersonHandlesKeepsItsConsigne(): void
    {
        $drawing = self::drawing();
        $drawing['nodes'][2]['config']['message'] = 'Read the quote, then approve or refuse with a reason.';
        $drawing['nodes'][0]['config']['message'] = 'Never kept.';
        $nodes = ProcessTemplates::checked($drawing)['nodes'];

        self::assertSame('Read the quote, then approve or refuse with a reason.', $nodes[2]['config']['message']);
        self::assertArrayNotHasKey('message', $nodes[0]['config']);
    }

    /** The Chat's home suggests a process only to someone it names among its launchers (20/11). */
    public function testTheHomeSuggestsOnlyWhatThePersonMayLaunch(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $workspace = $folder->getWorkspace();
        $me = (string) $owner->getId();

        self::assertTrue($steps->names([['type' => 'launcher', 'id' => null]], $workspace, $owner));
        self::assertTrue($steps->names([['type' => 'user', 'id' => 'someone'], ['type' => 'user', 'id' => $me]], $workspace, $owner));
        self::assertFalse($steps->names([['type' => 'user', 'id' => 'someone']], $workspace, $owner));
        // A position nobody here holds, a role only a project knows: not offered.
        self::assertFalse($steps->names([['type' => 'position', 'id' => 'bd'], ['type' => 'role', 'id' => 'client']], $workspace, $owner));
    }

    /** A « Wait » block may wait for an event of the folder rather than a time (26/10). */
    public function testAWaitForAnEventGoesOnWhenItComesFromTheFolder(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $drawing = self::drawing();
        $drawing['nodes'][1] = self::node('brief', 'wait', ['event' => 'task.completed', 'days' => 2]);
        $wait = ProcessTemplates::checked($drawing)['nodes'][1];
        self::assertSame(['event' => 'task.completed'], $wait['config']);
        self::assertSame([], $steps->start([], $wait, $folder, $owner));

        $workspace = (string) $folder->getWorkspace()->getId();
        $event = static fn (string $type, string $folderId): array => $store->create(
            'trigger_event',
            $workspace,
            (string) $owner->getId(),
            bin2hex(random_bytes(6)),
            ['type' => $type, 'folder_id' => $folderId, 'folders' => [$folderId, 'client']],
        );
        $since = time() - 5;
        self::assertNull($steps->outcome($wait, ['started_at' => $since], [$folder]));
        $event('task.completed', 'another-folder');
        $event('meeting.transcribed', (string) $folder->getId());
        self::assertNull($steps->outcome($wait, ['started_at' => $since], [$folder]));
        $event('task.completed', (string) $folder->getId());
        self::assertSame('next', $steps->outcome($wait, ['started_at' => $since], [$folder]));
        self::assertNull($steps->outcome($wait, ['started_at' => time() + 60], [$folder]));

        // 08/11: the project the run made for its tasks is not a folder « created inside » for it.
        $created = ['event' => 'folder.created'];
        $store->create('trigger_event', $workspace, (string) $owner->getId(), 'own', [
            'type' => 'folder.created', 'folder_id' => 'client', 'folders' => [(string) $folder->getId()],
            'source' => ['type' => 'work_folder', 'id' => (string) $folder->getId()],
        ]);
        self::assertNull($steps->outcome(['type' => 'wait', 'config' => $created], ['started_at' => $since], [$folder]));

        $drawing['nodes'][1]['config'] = ['event' => 'mission.succeeded'];
        $this->expectException(ValidationException::class);
        ProcessTemplates::checked($drawing);
    }

    /** 27/10: a task the process gives its launcher still tells them, in the bell and by e-mail. */
    public function testAProcessTellsWhoeverItGivesATaskEvenItsLauncher(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnSelf();
        $notices = $this->createMock(TaskNotices::class);
        $notices->expects(self::once())->method('fromProcess')
            ->with(self::isInstanceOf(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class), 'Nouveau prospect');
        $notices->expects(self::never())->method('assigned');
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class), $notices, $store,
            $this->createMock(EntityManagerInterface::class));
        $run = ['id' => 'run-1', 'payload' => ['name' => 'Nouveau prospect']];
        $node = ['id' => 'brief', 'type' => 'task', 'label' => 'Rédiger la proposition',
            'config' => ['who' => ['type' => 'launcher'], 'due_days' => 0]];

        $step = $steps->start($run, $node, $folder, $owner);
        self::assertSame((string) $owner->getId(), $step['assignee']);
    }

    /** 05/11: a choice follows the arrow of the answer picked; closed by hand without one, the run stops. */
    public function testAChoiceFollowsTheArrowOfTheAnswerPicked(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'start' => 'next',
            'end' => 'end',
            'choice' => 'option-1',
            default => 'next',
        });
        $drawing = [
            'name' => 'BU',
            'nodes' => [
                self::node('start', 'start'),
                self::node('bu', 'choice', ['who' => ['type' => 'launcher'], 'options' => ['Corporate', 'Pas de suite']]),
                self::node('brief', 'task'),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'bu'],
                ['from' => 'bu', 'to' => 'brief', 'port' => 'option-0'],
                ['from' => 'bu', 'to' => 'end', 'port' => 'option-1'],
                ['from' => 'brief', 'to' => 'end'],
            ],
        ];
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), $drawing);

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('done', $run['status']);
        self::assertArrayNotHasKey('brief', $run['payload']['steps']);
        self::assertSame('Pas de suite', $run['payload']['edges'][2]['label']);

        $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
        $task->method('getStatus')->willReturn(\WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus::DONE);
        $task->method('getMetadata')->willReturnOnConsecutiveCalls(['process_choice' => 1], []);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $real = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class), $this->createMock(TaskNotices::class), $store,
            $this->createMock(EntityManagerInterface::class));
        $node = ['type' => 'choice'];
        $taskId = '00000000-0000-0000-0000-000000000001';
        self::assertSame('option-1', $real->outcome($node, ['task_id' => $taskId], [$folder]));
        self::assertSame('!no_choice', $real->outcome($node, ['task_id' => $taskId], [$folder]));
    }

    public function testADesignatedPersonGetsTheBlocksGivenToTheirRole(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $picked = false;
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$picked): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'designate' => $picked ? 'next' : null,
                default => null,
            };
        });
        $started = [];
        $steps->method('start')->willReturnCallback(static function (array $run, array $node) use (&$started): array {
            $started[$node['id']] = $run['payload']['roles'] ?? [];

            return ['task_id' => '00000000-0000-0000-0000-00000000000' . count($started)];
        });
        $ownerId = (string) $owner->getId();
        $role = ['type' => 'role', 'id' => 'Responsable reco'];
        $drawing = [
            'name' => 'Reco',
            'nodes' => [
                self::node('start', 'start'),
                self::node('pick', 'designate', [
                    'who' => ['type' => 'launcher'], 'among' => [['type' => 'user', 'id' => $ownerId]],
                    'becomes' => '@Responsable reco',
                ]),
                self::node('write', 'task', ['who' => $role]),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'pick'], ['from' => 'pick', 'to' => 'write'],
                ['from' => 'write', 'to' => 'end'],
            ],
        ];
        $process = $templates->save((string) $folder->getWorkspace()->getId(), $ownerId, $drawing);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('Responsable reco', $run['payload']['nodes']['pick']['config']['becomes']);

        $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
        $task->method('getMetadata')->willReturn(['process_candidates' => [['id' => $ownerId, 'name' => 'Owner']]]);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->method('setMetadata')->willReturnSelf();
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        (new \ReflectionProperty($runs, 'tasks'))->setValue($runs, $tasks);

        try {
            $runs->designate($run, 'pick', $owner, 'someone-else', '');
            self::fail('A person the step did not offer was accepted.');
        } catch (ValidationException) {
        }
        $picked = true;
        $run = $runs->designate($run, 'pick', $owner, $ownerId, '');

        self::assertSame(['responsable reco' => $ownerId], $run['payload']['roles']);
        self::assertSame(['responsable reco' => $ownerId], $started['write']);
        self::assertSame('active', $run['payload']['steps']['write']['status']);
    }

    /** 11/11: « Share out » hands tasks to people chosen on the way; what follows waits for all of them. */
    public function testSharedOutTasksStartTogetherAndWhatFollowsWaitsForThem(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $done = [];
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step) use (&$done): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'share' => isset($step['shared']) ? 'next' : null,
                'task' => in_array($node['id'], $done, true) ? 'next' : null,
                'end' => 'end',
                default => null,
            };
        });
        $steps->method('start')->willReturn(['task_id' => '00000000-0000-0000-0000-000000000001']);
        $ownerId = (string) $owner->getId();
        $process = $templates->save((string) $folder->getWorkspace()->getId(), $ownerId, [
            'name' => 'Reco',
            'nodes' => [
                self::node('start', 'start'),
                self::node('split', 'share', ['who' => ['type' => 'launcher'], 'phase' => 'Recommandation']),
                self::node('check', 'task', ['who' => ['type' => 'launcher']]),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'split'], ['from' => 'split', 'to' => 'check'],
                ['from' => 'check', 'to' => 'end'],
            ],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['split']['status']);

        $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
        $task->method('getMetadata')->willReturn(['process_candidates' => [['id' => $ownerId, 'name' => 'Owner']]]);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->method('getAssignee')->willReturn($owner);
        $task->method('setStatus')->willReturnSelf();
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        (new \ReflectionProperty($runs, 'tasks'))->setValue($runs, $tasks);

        try {
            $runs->share($run, 'split', $owner, [['title' => 'Créas', 'person' => 'someone-else']]);
            self::fail('A task was handed to a person the step did not offer.');
        } catch (ValidationException) {
        }
        try {
            $runs->share($run, 'split', $owner, [['title' => 'Créas', 'person' => $ownerId, 'due' => '2027-02-31']]);
            self::fail('A day that does not exist was accepted.');
        } catch (ValidationException) {
        }
        try {
            $runs->share($run, 'split', $owner, [['title' => '', 'person' => '']]);
            self::fail('Nothing was handed out.');
        } catch (ValidationException) {
        }
        $run = $runs->share($run, 'split', $owner, [
            ['title' => 'Créas', 'person' => $ownerId, 'due_days' => 3],
            ['title' => 'Plan média', 'person' => $ownerId, 'due' => '2027-01-15', 'message' => 'Trois pistes, budget 2 M.'],
            ['title' => '', 'person' => ''],
        ]);

        $shared = array_values(array_filter(
            $run['payload']['nodes'],
            static fn (array $node): bool => str_starts_with((string) $node['id'], 'shared-') && $node['type'] === 'task',
        ));
        self::assertSame(['Créas', 'Plan média'], array_column($shared, 'label'));
        self::assertSame('Recommandation', $shared[0]['config']['phase']);
        self::assertSame(3, $shared[0]['config']['due_days']);
        self::assertSame('2027-01-15', date('Y-m-d', $shared[1]['config']['due_on']));
        self::assertSame('Trois pistes, budget 2 M.', $shared[1]['config']['message']);
        self::assertSame('done', $run['payload']['steps']['split']['status']);
        self::assertSame(2, $run['payload']['steps']['split']['shared']['count']);
        self::assertSame('active', $run['payload']['steps'][$shared[0]['id']]['status']);
        self::assertSame('active', $run['payload']['steps'][$shared[1]['id']]['status']);
        // What followed waits for both.
        self::assertArrayNotHasKey('check', $run['payload']['steps']);
        $done[] = $shared[0]['id'];
        $run = $runs->advance($run);
        self::assertArrayNotHasKey('check', $run['payload']['steps']);
        $done[] = $shared[1]['id'];
        $run = $runs->advance($run);
        self::assertSame('active', $run['payload']['steps']['check']['status']);
    }

    /** 11/11: one task handed out goes in line, without a fork. */
    public function testOneSharedOutTaskGoesInLine(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'share' => isset($step['shared']) ? 'next' : null,
                'end' => 'end',
                default => null,
            };
        });
        $steps->method('start')->willReturn(['task_id' => '00000000-0000-0000-0000-000000000001']);
        $ownerId = (string) $owner->getId();
        $process = $templates->save((string) $folder->getWorkspace()->getId(), $ownerId, [
            'name' => 'Reco',
            'nodes' => [self::node('start', 'start'), self::node('split', 'share', ['who' => ['type' => 'launcher']]), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'split'], ['from' => 'split', 'to' => 'end']],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
        $task->method('getMetadata')->willReturn(['process_candidates' => [['id' => $ownerId, 'name' => 'Owner']]]);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->method('getAssignee')->willReturn($owner);
        $task->method('setStatus')->willReturnSelf();
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        (new \ReflectionProperty($runs, 'tasks'))->setValue($runs, $tasks);

        $run = $runs->share($run, 'split', $owner, [['title' => 'Créas', 'person' => $ownerId]]);

        $kinds = array_count_values(array_column($run['payload']['nodes'], 'type'));
        self::assertSame(1, $kinds['task']);
        self::assertArrayNotHasKey('together', $kinds);
        $added = array_values(array_filter(array_keys($run['payload']['nodes']), static fn (string $one): bool => str_starts_with($one, 'shared-')))[0];
        self::assertContains(['from' => $added, 'to' => 'end', 'port' => 'next'], $run['payload']['edges']);
    }

    /** Audit 22/12: an « If » whose question is answered is foreseen, and an answer already given is the one suggested. */
    public function testWhatIsAlreadyAnsweredIsForeseenAndSuggested(): void
    {
        $if = ['id' => 'if', 'type' => 'if', 'config' => ['question' => 'Appel d’offres', 'op' => '=', 'value' => 'yes']];
        self::assertSame('no', ProcessSteps::foreseen($if, [['label' => 'Appel d’offres', 'value' => 'no']]));
        self::assertNull(ProcessSteps::foreseen($if, [['label' => 'Budget', 'value' => '3']]));
        self::assertNull(ProcessSteps::foreseen(['type' => 'task', 'config' => []], []));

        $answered = new \ReflectionMethod(ProcessRuns::class, 'answeredOption');
        $options = ['Une recommandation', 'Un projet créa'];
        self::assertSame(1, $answered->invoke(null, $options, [['label' => 'Type', 'value' => 'un projet créa']]));
        self::assertNull($answered->invoke(null, ['Oui', 'Non'], [['label' => 'Appel d’offres', 'value' => 'oui']]));
        self::assertNull($answered->invoke(null, $options, []));
    }

    public function testARoleIsThePersonTheRunDesignated(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner]);
        $real = new ProcessSteps($this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class), $assignees,
            $this->createMock(TaskNotices::class), $store,
            $this->createMock(EntityManagerInterface::class));
        $role = ['type' => 'role', 'id' => 'Responsable reco'];

        self::assertSame($owner, $real->person($role, $folder, $owner, ['responsable reco' => (string) $owner->getId()]));
        $this->expectException(RuntimeException::class);
        $real->person($role, $folder, $owner);
    }

    /** 06/11: chain and all say no at the first refusal, first takes the first answer; open tasks then close. */
    public function testAnApprovalBySeveralPeopleAnswersByItsMode(): void
    {
        [$runs, , $folder] = $this->engine();
        $status = [];
        $cancelled = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturnCallback(function (Id $taskId) use (&$status, &$cancelled) {
            $key = (string) $taskId;
            $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
            $task->method('getStatus')->willReturnCallback(static function () use (&$status, $key) {
                return $status[$key];
            });
            $task->method('setStatus')->willReturnCallback(static function () use (&$cancelled, $key, $task) {
                $cancelled[] = $key;

                return $task;
            });

            return $task;
        });
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class), $this->createMock(TaskNotices::class), $store,
            $this->createMock(EntityManagerInterface::class));
        $first = '00000000-0000-0000-0000-000000000001';
        $second = '00000000-0000-0000-0000-000000000002';
        $answer = static function (string $mode, array $given, array $queue = []) use ($steps, $folder, &$status) {
            $status = $given;
            $node = ['type' => 'approval', 'config' => ['mode' => $mode]];

            return $steps->outcome($node, ['task_ids' => array_keys($given), 'queue' => $queue], [$folder]);
        };
        $done = WorkFolderTaskStatus::DONE;
        $refused = WorkFolderTaskStatus::CANCELLED;
        $open = WorkFolderTaskStatus::TODO;

        self::assertNull($answer('all', [$first => $done, $second => $open]));
        self::assertSame('yes', $answer('all', [$first => $done, $second => $done]));
        self::assertSame('no', $answer('all', [$first => $refused, $second => $open]));
        self::assertSame([$second], $cancelled);
        self::assertSame('yes', $answer('first', [$first => $open, $second => $done]));
        self::assertSame([$second, $first], $cancelled);
        self::assertSame(ProcessSteps::PASS_ON, $answer('chain', [$first => $done], ['next-person']));
        self::assertSame('yes', $answer('chain', [$first => $done, $second => $done]));
        self::assertSame('no', $answer('chain', [$first => $refused]));
    }

    /** 06/11: everyone gets the task at once, or only the first of a chain while the others wait their turn. */
    public function testAnApprovalBySeveralPeopleGivesATaskToEach(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $other]);
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnSelf();
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees,
            $this->createMock(TaskNotices::class), $store, $this->createMock(EntityManagerInterface::class));
        $run = ['id' => 'run-1', 'payload' => ['name' => 'Visuels']];
        $node = static fn (string $mode): array => ['id' => 'ok', 'type' => 'approval', 'label' => 'Les visuels',
            'config' => [
                'who' => ['type' => 'launcher'], 'due_days' => 0, 'mode' => $mode,
                'others' => [['type' => 'user', 'id' => (string) $other->getId()]],
            ]];

        $all = $steps->start($run, $node('all'), $folder, $owner);
        self::assertCount(2, $all['task_ids']);
        self::assertSame([(string) $owner->getId(), (string) $other->getId()], $all['assignees']);
        self::assertSame([], $all['queue']);

        $chain = $steps->start($run, $node('chain'), $folder, $owner);
        self::assertCount(1, $chain['task_ids']);
        self::assertSame([(string) $other->getId()], $chain['queue']);
        $next = $steps->passOn($run, $node('chain'), $chain, $folder, $owner);
        self::assertCount(2, $next['task_ids']);
        self::assertSame([(string) $other->getId()], $next['assignees']);
        self::assertSame([], $next['queue']);
    }

    /** 07/11, Yves: several people on a task, a choice or a designation each get a task of their own. */
    public function testATaskAChoiceOrADesignationForSeveralPeopleGivesATaskToEach(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $other]);
        $status = [];
        $metadata = [];
        $cancelled = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnSelf();
        $tasks->method('ofId')->willReturnCallback(function (Id $taskId) use (&$status, &$metadata, &$cancelled) {
            $key = (string) $taskId;
            $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
            $task->method('getStatus')->willReturnCallback(static fn () => $status[$key]);
            $task->method('getMetadata')->willReturnCallback(static fn () => $metadata[$key] ?? []);
            $task->method('setStatus')->willReturnCallback(static function () use (&$cancelled, $key, $task) {
                $cancelled[] = $key;

                return $task;
            });

            return $task;
        });
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees,
            $this->createMock(TaskNotices::class), $store, $this->createMock(EntityManagerInterface::class));
        $others = ['others' => [['type' => 'user', 'id' => (string) $other->getId()]]];

        $given = $steps->start(['id' => 'run-1', 'payload' => ['name' => 'Brief']], ['id' => 't', 'type' => 'task',
            'label' => 'Lire le brief', 'config' => ['who' => ['type' => 'launcher'], 'due_days' => 0] + $others], $folder, $owner);
        self::assertCount(2, $given['task_ids']);
        self::assertSame([(string) $owner->getId(), (string) $other->getId()], $given['assignees']);
        // The kept drawing keeps the others of a task.
        self::assertSame($others['others'], ProcessTemplates::checked(['name' => 'Brief', 'nodes' => [
            self::node('start', 'start'), self::node('t', 'task', ['who' => ['type' => 'launcher']] + $others), self::node('end', 'end'),
        ], 'edges' => [['from' => 'start', 'to' => 't'], ['from' => 't', 'to' => 'end']]])['nodes'][1]['config']['others']);

        $first = '00000000-0000-0000-0000-000000000001';
        $second = '00000000-0000-0000-0000-000000000002';
        $answer = static function (string $type, array $given, array $answers = []) use ($steps, $folder, &$status, &$metadata) {
            $status = $given;
            $metadata = $answers;

            return $steps->outcome(['type' => $type, 'config' => []], ['task_ids' => array_keys($given)], [$folder]);
        };
        $done = WorkFolderTaskStatus::DONE;
        $open = WorkFolderTaskStatus::TODO;
        $closed = WorkFolderTaskStatus::CANCELLED;

        // A task waits for everyone.
        self::assertNull($answer('task', [$first => $done, $second => $open]));
        self::assertSame('next', $answer('task', [$first => $done, $second => $closed]));
        // A choice takes the first answer and closes the other task; a task closed by hand chose nothing.
        self::assertSame('option-1', $answer('choice', [$first => $open, $second => $done], [$second => ['process_choice' => 1]]));
        self::assertSame([$first], $cancelled);
        self::assertNull($answer('choice', [$first => $closed, $second => $open]));
        self::assertSame('!no_choice', $answer('choice', [$first => $closed, $second => $closed]));
        self::assertSame('next', $answer('designate', [$first => $done, $second => $open], [$first => ['process_designated' => 'u']]));
    }

    /** 06/11 on the recette: someone who cannot see the folder stops the step instead of being left out. */
    public function testAnApprovalStopsWhenOneOfItsPeopleCannotSeeTheFolder(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner]);
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->expects(self::never())->method('add');
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees,
            $this->createMock(TaskNotices::class), $store, $this->createMock(EntityManagerInterface::class));

        $this->expectExceptionMessage('no_one');
        $steps->start(['id' => 'run-1', 'payload' => ['name' => 'Visuels']], ['id' => 'ok', 'type' => 'approval',
            'label' => 'Les visuels', 'config' => [
                'who' => ['type' => 'launcher'], 'due_days' => 0, 'mode' => 'chain',
                'others' => [['type' => 'user', 'id' => (string) $other->getId()]],
            ]], $folder, $owner);
    }

    /** 06/11: « forbidden » leaves people out of a block; when nobody is left, the step stops. */
    public function testAForbiddenPersonIsNeverGivenTheBlock(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $other]);
        $steps = $this->steps($runs, $assignees);
        $run = ['id' => 'run-1', 'payload' => ['name' => 'Poste']];
        $launcher = ['type' => 'launcher'];
        $node = static fn (string $mode): array => ['id' => 'ok', 'type' => 'approval', 'label' => 'Ouvrir le poste',
            'config' => [
                'who' => $launcher, 'due_days' => 0, 'mode' => $mode, 'forbidden' => [$launcher],
                'others' => [['type' => 'user', 'id' => (string) $other->getId()]],
            ]];

        $all = $steps->start($run, $node('all'), $folder, $owner);
        self::assertSame([(string) $other->getId()], $all['assignees']);
        self::assertSame([(string) $owner->getId()], $all['forbidden']);

        $this->expectExceptionMessage('forbidden');
        $steps->start($run, $node('one'), $folder, $owner);
    }

    /** 06/11: whoever launched cannot answer in another's place a block that forbids them. */
    public function testTheLauncherDoesNotAnswerABlockThatForbidsThem(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $taskId = '01a1aff4-3c04-7092-bfe8-637f62923640';
        $steps->method('start')->willReturn(['task_id' => $taskId, 'forbidden' => [(string) $owner->getId()]]);
        $steps->method('outcome')->willReturnCallback(
            static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null,
        );
        $task = $this->createMock(WorkFolderTaskEntity::class);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->method('getAssignee')->willReturn($other);
        $tasks = (new \ReflectionProperty($runs, 'tasks'))->getValue($runs);
        $tasks->method('ofId')->willReturn($task);
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $process = $templates->save($workspaceId, (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner);
        $run['payload']['steps']['check'] = [
            'status' => 'active', 'task_id' => $taskId, 'forbidden' => [(string) $owner->getId()],
        ];
        $run['payload']['nodes']['check']['type'] = 'approval';

        $this->expectException(ValidationException::class);
        $runs->decide($run, 'check', $owner, true, '');
    }

    /** 06/11: a block told to several people tells each; a waiting block reminds, then says it is late. */
    public function testNotifyRemindAndLate(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        [$other] = Fixtures::userAndWorkspace();
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $other]);
        $notices = $this->createMock(TaskNotices::class);
        $told = [];
        $notices->method('notice')->willReturnCallback(
            static function (UserEntity $person, $folder, string $kind, callable $line) use (&$told): void {
                $told[] = (string) $person->getId() . ' ' . $line();
            },
        );
        $steps = $this->steps($runs, $assignees, $notices);
        $run = ['id' => 'run-1', 'payload' => ['name' => 'Poste']];
        $ownerId = (string) $owner->getId();
        $otherId = (string) $other->getId();

        $steps->start($run, ['id' => 'n', 'type' => 'notify', 'label' => 'Ouvert', 'config' => [
            'who' => ['type' => 'launcher'], 'message' => 'Le poste est ouvert.',
            'others' => [['type' => 'user', 'id' => $otherId]],
        ]], $folder, $owner);
        self::assertSame([$ownerId . ' Le poste est ouvert.', $otherId . ' Le poste est ouvert.'], $told);

        $told = [];
        $node = ['id' => 't', 'type' => 'task', 'label' => 'Publier', 'config' => [
            'who' => ['type' => 'launcher'], 'due_days' => 1, 'remind_days' => 1,
            'late_who' => ['type' => 'user', 'id' => $ownerId],
        ]];
        $waiting = ['started_at' => time() - 90000, 'assignee' => $otherId];
        $kept = $steps->followUp($run, $node, $waiting, $folder, $owner);
        self::assertCount(2, $told);
        self::assertStringStartsWith($otherId . ' ', $told[0]);
        self::assertStringStartsWith($ownerId . ' ', $told[1]);
        self::assertArrayHasKey('reminded_at', $kept);
        self::assertArrayHasKey('late_told', $kept);

        // Told once each: the reminder waits another day, lateness is never said twice.
        $told = [];
        $steps->followUp($run, $node, $waiting + $kept, $folder, $owner);
        self::assertSame([], $told);

        // 11/11, a rhythm: one reminder after each delay, then no more.
        $rhythm = ['id' => 'r', 'type' => 'task', 'label' => 'Relancer', 'config' => [
            'who' => ['type' => 'launcher'], 'remind_plan' => [1, 2],
        ]];
        $step = ['started_at' => time() - 90000, 'assignee' => $otherId];
        $first = $steps->followUp($run, $rhythm, $step, $folder, $owner);
        self::assertSame(1, $first['reminders']);
        self::assertSame([], $steps->followUp($run, $rhythm, $first + $step, $folder, $owner));
        $later = ['reminded_at' => time() - 2 * 86400 - 60] + $first + $step;
        $second = $steps->followUp($run, $rhythm, $later, $folder, $owner);
        self::assertSame(2, $second['reminders']);
        $over = ['reminded_at' => time() - 30 * 86400] + $second + $step;
        self::assertSame([], $steps->followUp($run, $rhythm, $over, $folder, $owner));
    }

    /** 06/11: a chain gives the next person their task after a yes, then the run goes on. */
    public function testAChainApprovalPassesOnToTheNextPerson(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $ports = [ProcessSteps::PASS_ON, 'yes'];
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$ports): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'end' => 'end',
                'approval' => array_shift($ports),
                default => 'next',
            };
        });
        $steps->method('start')->willReturn(['task_id' => 'task-1', 'task_ids' => ['task-1'], 'queue' => ['u2']]);
        $steps->expects(self::once())->method('passOn')
            ->willReturn(['task_id' => 'task-2', 'task_ids' => ['task-1', 'task-2'], 'queue' => []]);
        $drawing = self::drawing();
        $drawing['nodes'][2]['config'] = [
            'who' => ['type' => 'launcher'], 'mode' => 'chain', 'others' => [['type' => 'user', 'id' => 'u2']],
        ];
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), $drawing);

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('done', $run['status']);
        self::assertSame(['task-1', 'task-2'], $run['payload']['steps']['check']['task_ids']);
        self::assertSame(
            ['start:next', 'brief:next', 'check:yes', 'end:end'],
            array_map(static fn (array $entry): string => $entry['node'] . ':' . $entry['port'], $run['payload']['history']),
        );
    }

    /** 06/11: « the first to come » starts both blocks; the first to end goes on and closes the other. */
    public function testTheFirstToComeClosesTheOtherBlock(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturnCallback(
            static fn (array $run, array $node): array => $node['type'] === 'task'
                ? ['task_id' => '01a1aff4-3c04-7092-bfe8-637f62923640']
                : [],
        );
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'task' => null,
            'end' => 'end',
            default => 'next',
        });
        $task = $this->createMock(WorkFolderTaskEntity::class);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->expects(self::once())->method('setStatus')->with(WorkFolderTaskStatus::CANCELLED);
        $tasks = (new \ReflectionProperty($runs, 'tasks'))->getValue($runs);
        $tasks->method('ofId')->willReturn($task);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Promesse',
            'nodes' => [
                self::node('start', 'start'),
                self::node('race', 'race'),
                self::node('signed', 'task'),
                ['id' => 'week', 'type' => 'wait', 'label' => '7 jours', 'config' => ['days' => 7]],
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'race'],
                ['from' => 'race', 'to' => 'signed'],
                ['from' => 'race', 'to' => 'week'],
                ['from' => 'signed', 'to' => 'end'],
                ['from' => 'week', 'to' => 'end'],
            ],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('done', $run['status']);
        self::assertSame('skipped', $run['payload']['steps']['signed']['status']);
        self::assertSame(
            ['start:next', 'race:next', 'week:next', 'signed:skipped', 'end:end'],
            array_map(
                static fn (array $entry): string => $entry['node'] . ':' . $entry['port'],
                $run['payload']['history'],
            ),
        );

        // One arrow only: there is nothing to race.
        $this->expectExceptionMessage('at least two arrows');
        $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Seul',
            'nodes' => [self::node('start', 'start'), self::node('race', 'race'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'race'], ['from' => 'race', 'to' => 'end']],
        ]);
    }

    /** 07/11: « at the same time » starts its blocks and goes on once they, and what follows them, are over. */
    public function testAtTheSameTimeWaitsForEveryBranch(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $done = new \ArrayObject();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'task' => isset($done[$node['id']]) ? 'next' : null,
            'end' => 'end',
            default => 'next',
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Recommandation',
            'nodes' => [
                self::node('start', 'start'),
                self::node('both', 'together'),
                self::node('media', 'task'),
                self::node('visuals', 'task'),
                self::node('check', 'task'),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'both'],
                ['from' => 'both', 'to' => 'media', 'port' => 'next'],
                ['from' => 'both', 'to' => 'visuals', 'port' => 'next'],
                ['from' => 'visuals', 'to' => 'check'],
                ['from' => 'both', 'to' => 'end', 'port' => 'after'],
            ],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['media']['status']);
        self::assertSame('active', $run['payload']['steps']['visuals']['status']);

        // Both blocks over, but what follows the visuals is still at work: still waiting.
        $done['media'] = $done['visuals'] = true;
        $run = $runs->advance($run);
        self::assertSame('active', $run['payload']['steps']['both']['status']);
        self::assertArrayNotHasKey('end', $run['payload']['steps']);

        $done['check'] = true;
        $run = $runs->advance($run);
        self::assertSame('done', $run['status']);
        self::assertSame(
            ['start:next', 'media:next', 'visuals:next', 'check:next', 'both:after', 'end:end'],
            array_map(
                static fn (array $entry): string => $entry['node'] . ':' . $entry['port'],
                $run['payload']['history'],
            ),
        );

        // One block only: nothing to do at the same time.
        $this->expectExceptionMessage('at least two arrows');
        $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Seul',
            'nodes' => [self::node('start', 'start'), self::node('both', 'together'), self::node('end', 'end')],
            'edges' => [
                ['from' => 'start', 'to' => 'both'], ['from' => 'both', 'to' => 'end', 'port' => 'next'],
                ['from' => 'both', 'to' => 'end', 'port' => 'after'],
            ],
        ]);
    }

    public function testTheHeadSaysWhoLaunchesAndWhatFollows(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): string => $node['type'] === 'end' ? 'end' : 'next');
        // Nobody of the position « Business Developer » here: the owner may not launch « Devis » by hand.
        $steps->method('people')->willReturn([]);
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $short = static fn (string $name, array $head = []): array => $head + [
            'name' => $name,
            'nodes' => [self::node('start', 'start'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'end']],
        ];
        $quote = $templates->save($workspaceId, (string) $owner->getId(), $short('Devis', [
            'launched_by' => [['type' => 'position', 'id' => 'bd'], ['type' => 'launcher'], ['type' => 'position', 'id' => 'bd']],
        ]));
        $this->assertSame([['type' => 'position', 'id' => 'bd']], $quote['launched_by']);
        $this->assertFalse($runs->mayLaunch($quote, $folder, $owner));
        $steps->method('names')->willReturn(false);
        $this->assertFalse($runs->mayOffer($quote, $folder->getWorkspace(), $owner));
        try {
            $runs->launch($quote['id'], $folder, $owner);
            $this->fail('A process launched by other people was launched.');
        } catch (\Presentation\Validation\ValidationException) {
        }

        // « Prospect » then « Devis »: at its end, « Devis » starts on its own, even for someone who may not launch it.
        $prospect = $templates->save($workspaceId, (string) $owner->getId(), $short('Prospect', ['then' => $quote['id']]));
        $this->assertTrue($runs->mayLaunch($prospect, $folder, $owner));
        $this->assertTrue($runs->mayOffer($prospect, $folder->getWorkspace(), $owner), 'nobody named: anyone');
        $first = $runs->launch($prospect['id'], $folder, $owner);
        $this->assertSame('done', $first['status']);
        $this->assertNotEmpty($first['payload']['followed_by']);
        $this->assertSame(['Devis', 'Prospect'], array_column($runs->ofFolder($folder), 'name'));

        // A process never follows itself, and a loop of two stops after ten runs.
        $prospect = $templates->save($workspaceId, (string) $owner->getId(), ['id' => $prospect['id']] + $short('Prospect', ['then' => $prospect['id']]));
        $this->assertSame('', $prospect['then']);
        $templates->save($workspaceId, (string) $owner->getId(), ['id' => $quote['id']] + $short('Devis', ['then' => $prospect['id']]));
        $templates->save($workspaceId, (string) $owner->getId(), ['id' => $prospect['id']] + $short('Prospect', ['then' => $quote['id']]));
        $runs->launch($prospect['id'], $folder, $owner);
        $this->assertCount(2 + 11, $runs->ofFolder($folder));
    }

    /** 07/11: the form filled at launch; its answers fill the {information} of the blocks, and go on to « then ». */
    public function testTheFormAtLaunchFillsTheBlocks(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): string => $node['type'] === 'end' ? 'end' : 'next');
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $ask = [['label' => 'Nom du prospect', 'type' => 'text'], ['label' => 'Digital', 'type' => 'yesno'], ['label' => ' ', 'type' => 'text']];
        $quote = $templates->save($workspaceId, (string) $owner->getId(), [
            'name' => 'Devis', 'ask' => [['label' => 'nom du prospect', 'type' => 'text']],
            'nodes' => [self::node('start', 'start'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'end']],
        ]);
        $prospect = $templates->save($workspaceId, (string) $owner->getId(), [
            'name' => 'Prospect', 'ask' => $ask, 'then' => $quote['id'],
            'nodes' => [self::node('start', 'start'), self::node('call', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'call'], ['from' => 'call', 'to' => 'end']],
        ]);
        $this->assertCount(2, $prospect['ask']);

        try {
            $runs->launch($prospect['id'], $folder, $owner, 0, ['Nom du prospect' => 'Orange', 'Digital' => 'peut-être']);
            $this->fail('A form badly answered launched the process.');
        } catch (ValidationException) {
        }

        $run = $runs->launch($prospect['id'], $folder, $owner, 0, ['nom du prospect' => ' Orange ', 'Digital' => 'yes']);
        $this->assertSame(['Orange', 'yes'], array_column($run['payload']['answers'], 'value'));
        // From the Chat (recette 11/12): a label of several words comes in backticks, a yes/no as « Non ».
        $chat = $runs->launch($prospect['id'], $folder, $owner, 0, ['`Nom  du prospect`' => 'Orange', '`Digital`' => 'Non']);
        $this->assertSame(['Orange', 'no'], array_column($chat['payload']['answers'], 'value'));
        $typed = ProcessRuns::validateAnswers([['label' => "Secteur d'activité", 'type' => 'text']], ['`Secteur d’activité`' => 'Beauté']);
        $this->assertSame('Beauté', $typed[0]['value']);
        $node = ['id' => 'n', 'type' => 'notify', 'label' => 'Appeler {Nom du prospect}', 'config' => [
            'message' => 'Digital : {digital} ; {inconnu}',
        ]];
        $filled = ProcessSteps::filled($node, $run['payload']['answers']);
        $this->assertSame('Appeler Orange', $filled['label']);
        $this->assertSame('Digital : Yes ; {inconnu}', $filled['config']['message']);
        // « Devis » follows and takes the answer of the same question.
        $quoteRun = $runs->get($run['payload']['followed_by'], $workspaceId);
        $this->assertSame([['label' => 'nom du prospect', 'type' => 'text', 'value' => 'Orange']], $quoteRun['payload']['answers']);
    }

    /** 07/11: « If » compares an answer of the form: numbers as numbers, words without accents, yes / no. */
    public function testIfDecidesFromTheFormAtLaunch(): void
    {
        $answers = [
            ['label' => 'Digital', 'type' => 'yesno', 'value' => 'yes'],
            ['label' => 'Budget', 'type' => 'text', 'value' => '6 500 000 FCFA'],
            ['label' => 'Secteur', 'type' => 'text', 'value' => 'Télécoms et médias'],
        ];
        $if = static fn (string $question, string $op, string $value): string => ProcessSteps::decided(
            ['question' => $question, 'op' => $op, 'value' => $value],
            $answers,
        );
        $this->assertSame('yes', $if('digital', '=', 'Oui'));
        $this->assertSame('no', $if('Digital', '=', 'non'));
        $this->assertSame('yes', $if('Budget', '>=', '5 000 000'));
        $this->assertSame('no', $if('Budget', '<', '5000000'));
        $this->assertSame('yes', $if('Secteur', 'has', 'telecoms'));
        $this->assertSame('yes', $if('Secteur', '!=', 'banque'));
        $this->assertSame('no', $if('Secteur', '>', '3'));
        $this->assertSame('no', $if('Inconnu', '=', 'oui'));

        try {
            ProcessTemplates::checked([
                'name' => 'P', 'ask' => [['label' => 'Digital', 'type' => 'yesno']],
                'nodes' => [
                    self::node('start', 'start'),
                    ['id' => 'if', 'type' => 'if', 'config' => ['question' => 'budget', 'op' => '>', 'value' => '1']],
                    self::node('end', 'end'),
                ],
                'edges' => [
                    ['from' => 'start', 'to' => 'if'], ['from' => 'if', 'to' => 'end', 'port' => 'yes'],
                    ['from' => 'if', 'to' => 'end', 'port' => 'no'],
                ],
            ]);
            $this->fail('An « If » on a question not asked was saved.');
        } catch (ValidationException) {
        }
    }

    /** 07/11: a process that starts alone is launched on the folder of the event, by whoever created it. */
    public function testAProcessStartsAloneOnAnEventOfItsKind(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturn(null);
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $simple = static fn (string $name, ?array $starts): array => [
            'name' => $name, 'starts' => $starts, 'launched_by' => [['type' => 'user', 'id' => 'someone-else']],
            'nodes' => [self::node('start', 'start'), self::node('call', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'call'], ['from' => 'call', 'to' => 'end']],
        ];
        // Lot 1 of « Projets » (18/11): « a project » saved before reads as any folder, « a client » as a Projet.
        $onAny = $templates->save($workspaceId, (string) $owner->getId(), $simple('Projet', ['event' => 'folder.created', 'folder_type' => 'project']));
        $onProjet = $templates->save($workspaceId, (string) $owner->getId(), $simple('Client', ['event' => 'folder.created', 'folder_type' => 'client']));
        $this->assertSame('top', ($onProjet['payload'] ?? $onProjet)['starts']['folder_type']);
        $templates->save($workspaceId, (string) $owner->getId(), $simple('Document', ['event' => 'folder.document_added']));
        $templates->save($workspaceId, (string) $owner->getId(), $simple('Main', ['event' => 'task.completed']));
        $this->assertNull($templates->get($templates->all($workspaceId)[0]['id'], $workspaceId)['payload']['starts']);

        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $event = $store->create('process_event', $workspaceId, (string) $owner->getId(), 'e1', [
            'type' => 'folder.created', 'folder_id' => (string) $folder->getId(),
        ]);
        $runs->startAlone($event);

        $started = iterator_to_array($store->all(ProcessRuns::KIND, $workspaceId), false);
        $ids = array_column(array_column($started, 'payload'), 'process_id');
        sort($ids);
        $wanted = [$onAny['id'], $onProjet['id']];
        sort($wanted);
        $this->assertSame($wanted, $ids);
        $this->assertTrue($started[0]['payload']['alone']);
        $this->assertSame((string) $owner->getId(), $started[0]['payload']['launcher_id']);
        $this->assertSame('done', $store->get($event['id'])['status']);
    }

    /** 08/11: a meeting planned so many days ahead; the meeting that came is kept, for its decided tasks. */
    public function testAMeetingIsPlannedAndKeptOnceItCame(): void
    {
        self::assertSame((int) strtotime('today +2 days 16:00'), ProcessSteps::meetAt(['days' => 2, 'hour' => 16]));
        $checked = ProcessTemplates::checked(['name' => 'R', 'nodes' => [
            self::node('start', 'start'), self::node('m', 'meeting', ['who' => ['type' => 'launcher'], 'meet' => ['days' => 99, 'hour' => 30]]),
            self::node('end', 'end'),
        ], 'edges' => [['from' => 'start', 'to' => 'm'], ['from' => 'm', 'to' => 'end']]]);
        self::assertSame(['days' => 60, 'hour' => 23], $checked['nodes'][1]['config']['meet']);

        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'meeting' => ProcessSteps::HELD_PORT . 'meeting-42',
            'end' => 'end',
            default => 'next',
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), $checked);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('meeting-42', $run['payload']['steps']['m']['meeting_id']);
        self::assertSame('done', $run['payload']['steps']['m']['status']);
    }

    /** 08/11: a « Document » from an Editor model: made in the folder at the start; its task done ends it. */
    public function testADocumentIsMadeFromAModel(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $added = [];
        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents->method('add')->willReturnCallback(static function ($document) use (&$added, $documents) {
            $added[] = $document;

            return $documents;
        });
        $task = $this->createMock(WorkFolderTaskEntity::class);
        $task->method('getId')->willReturn(new Id('01a1bc9c-97e2-713d-b85e-701071a28810'));
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::DONE);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        $assignees = $this->createMock(TaskAssignee::class);
        $steps = new ProcessSteps(
            $tasks,
            $documents,
            $assignees,
            $this->createMock(TaskNotices::class),
            (new \ReflectionProperty($runs, 'store'))->getValue($runs),
            $this->createMock(EntityManagerInterface::class),
            documentTemplates: new \Presentation\Services\DocumentTemplates(),
        );
        $node = self::node('brief', 'document', ['who' => ['type' => 'launcher'], 'template' => 'brief']);
        $made = (new \ReflectionMethod($steps, 'drafted'))->invoke($steps, $node, $folder, $owner);
        self::assertCount(1, $added);
        self::assertSame((string) $added[0]->getId(), $made['document_id']);
        self::assertSame($folder, $added[0]->getWorkFolder());
        self::assertSame('next', $steps->outcome($node, ['started_at' => time(), 'task_id' => '01a1bc9c-97e2-713d-b85e-701071a28810'] + $made, [$folder]));
        self::assertSame([], (new \ReflectionMethod($steps, 'drafted'))->invoke($steps, self::node('x', 'document', ['template' => 'nothing']), $folder, $owner));
    }

    /** 08/12: a process started at its call address, as n8n's webhook: its key, the answers sent, its folder. */
    public function testAProcessStartsAtItsCallAddress(): void
    {
        [$runs, $templates, $folder, $owner, $steps, $store] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturn(null);
        $steps->method('people')->willReturn([]);
        $folders = (new \ReflectionProperty($runs, 'folders'))->getValue($runs);
        $folders->method('filterByWorkspace')->willReturnSelf();
        $folders->method('filterNotTrashed')->willReturnSelf();
        $folders->method('search')->willReturnSelf();
        $folders->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$folder]));
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $drawing = [
            'name' => 'Prospect', 'starts' => ['event' => 'call', 'on' => 'Site'],
            // « Launched by » is for hands: a call starts it anyway.
            'launched_by' => [['type' => 'position', 'id' => 'nobody']],
            'ask' => [['label' => 'Nom', 'type' => 'text']],
            'nodes' => [self::node('start', 'start'), self::node('pay', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'pay'], ['from' => 'pay', 'to' => 'end']],
        ];
        $process = $templates->save($workspaceId, (string) $owner->getId(), $drawing);
        $code = static function (callable $call): string {
            try {
                $call();
            } catch (\AgentWork\Domain\MissionException $error) {
                return $error->reason;
            }

            return 'started';
        };
        self::assertSame('process_not_found', $code(fn () => $runs->called($process['id'], 'awp_x', ['Nom' => 'A'])));
        $key = $runs->callKey($process['id'], $workspaceId, $owner);
        self::assertStringStartsWith('awp_', $key);
        self::assertSame('process_not_found', $code(fn () => $runs->called($process['id'], 'awp_wrong', ['Nom' => 'A'])));

        $run = $runs->called($process['id'], $key, ['nom' => 'Hôtel Lagune']);
        self::assertSame('Hôtel Lagune', $run['payload']['answers'][0]['value']);
        self::assertSame((string) $folder->getId(), $run['payload']['folder_id']);
        self::assertSame('process_rate_limited', $code(fn () => $runs->called($process['id'], $key, ['Nom' => 'B'])));

        // A new key: the one before stops. An answer missing is said.
        $again = $runs->callKey($process['id'], $workspaceId, $owner);
        $call = $store->byKey(ProcessRuns::CALL_KIND, $workspaceId, 'process-call:' . $process['id']);
        $call['payload']['last_called_at'] = 0;
        $store->save($call);
        self::assertSame('process_not_found', $code(fn () => $runs->called($process['id'], $key, ['Nom' => 'C'])));
        $this->expectException(\Presentation\Validation\ValidationException::class);
        $runs->called($process['id'], $again, []);
    }

    /** 08/11: a process on a date: its schedule kept with it, launched on the folder written, then next month. */
    public function testAProcessStartsOnItsDate(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturn(null);
        $folders = (new \ReflectionProperty($runs, 'folders'))->getValue($runs);
        $folders->method('filterByWorkspace')->willReturnSelf();
        $folders->method('filterNotTrashed')->willReturnSelf();
        $folders->method('search')->willReturnSelf();
        $folders->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$folder]));
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $starts = ['event' => 'schedule', 'at' => date('Y-m-d', time() - 86400), 'every' => 'month', 'on' => ' site '];
        $process = $templates->save($workspaceId, (string) $owner->getId(), [
            'name' => 'Paie', 'starts' => $starts,
            'nodes' => [self::node('start', 'start'), self::node('pay', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'pay'], ['from' => 'pay', 'to' => 'end']],
        ]);
        self::assertSame('site', $process['starts']['on']);
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $schedules = $store->list(ProcessTemplates::SCHEDULE_KIND, $workspaceId);
        self::assertCount(1, $schedules);
        self::assertGreaterThan(time(), $schedules[0]['next_at']);

        $schedules[0]['next_at'] = time() - 1;
        $runs->startScheduled($schedules[0]);
        $started = iterator_to_array($store->all(ProcessRuns::KIND, $workspaceId), false);
        self::assertSame([$process['id']], array_column(array_column($started, 'payload'), 'process_id'));
        self::assertGreaterThan(time(), $store->get($schedules[0]['id'])['next_at']);
        self::assertSame('pending', $store->get($schedules[0]['id'])['status']);

        // Launched by hand again: the old schedule is done, a new one kept.
        $templates->save($workspaceId, (string) $owner->getId(), ['id' => $process['id'], 'starts' => null] + $process);
        self::assertSame(['done'], array_column($store->list(ProcessTemplates::SCHEDULE_KIND, $workspaceId), 'status'));
    }

    /** 30/12: a process on a date starts at the hour chosen, where the person is, summer or winter. */
    public function testADateStartsAtTheHourChosen(): void
    {
        $starts = ['event' => 'schedule', 'at' => '2027-03-22', 'time' => '14:30', 'every' => 'week', 'on' => 'Paie'];
        $paris = ProcessTemplates::starts($starts + ['timezone' => 'Europe/Paris']);
        $at = static fn (string $utc): int => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
        self::assertSame($at('2027-03-22 13:30'), ProcessTemplates::nextLaunch($paris, $at('2027-03-01')));
        self::assertSame($at('2027-03-29 12:30'), ProcessTemplates::nextLaunch($paris, $at('2027-03-22 13:30')));

        // The 31st falls on the last day of a shorter month, and comes back to the 31st.
        $monthly = ['at' => '2027-01-31', 'every' => 'month'] + $paris;
        self::assertSame($at('2027-02-28 13:30'), ProcessTemplates::nextLaunch($monthly, $at('2027-02-01')));
        self::assertSame($at('2027-03-31 12:30'), ProcessTemplates::nextLaunch($monthly, $at('2027-03-01')));

        // Saved before the hour could be chosen: 8 a.m., as before.
        $old = ['event' => 'schedule', 'folder_type' => '', 'at' => '2027-03-22', 'every' => '', 'on' => 'Paie'];
        self::assertSame($at('2027-03-22 08:00'), ProcessTemplates::nextLaunch($old, $at('2027-03-01')));
    }

    /** 30/12: the hour is changed alone; a colleague elsewhere who changes the rest leaves it where it was. */
    public function testTheHourStaysTheOneOfWhoeverChoseIt(): void
    {
        [, $templates, $folder, $owner, , $store] = $this->engine();
        [$space, $person] = [(string) $folder->getWorkspace()->getId(), (string) $owner->getId()];
        $starts = ['event' => 'schedule', 'at' => '2099-01-05', 'every' => '', 'on' => 'Site'];
        $made = $templates->save($space, $person, [
            'starts' => $starts + ['time' => '09:00', 'timezone' => 'Africa/Abidjan'],
        ] + self::drawing());
        $elsewhere = $templates->save($space, $person, [
            'id' => $made['id'], 'starts' => ['timezone' => 'Asia/Tokyo'] + $made['starts'],
        ] + self::drawing());
        self::assertSame('Africa/Abidjan', $elsewhere['starts']['timezone']);

        $changed = ['time' => '17:15', 'timezone' => 'Asia/Tokyo'] + $made['starts'];
        $moved = $templates->updateStarts($made['id'], $space, $person, $changed);
        self::assertSame(['17:15', 'Asia/Tokyo'], [$moved['starts']['time'], $moved['starts']['timezone']]);
        self::assertCount(4, $moved['nodes'], 'the rest of the process is left as it was');
        $planned = array_filter(
            $store->list(ProcessTemplates::SCHEDULE_KIND, $space, null, 10),
            static fn (array $record): bool => $record['status'] === 'pending',
        );
        $tokyo = new \DateTimeImmutable('2099-01-05 17:15', new \DateTimeZone('Asia/Tokyo'));
        self::assertSame([$tokyo->getTimestamp()], array_values(array_column($planned, 'next_at')));
    }

    /** 30/12: the end of an Agent's work moves its own run on at once, whatever happens to it. */
    public function testTheEndOfAnAgentsWorkMovesItsRunOn(): void
    {
        [$runs, $templates, $folder, $owner, $steps, $store] = $this->engine();
        $isOver = false;
        $steps->method('start')->willReturn(['mission_id' => 'mission-1']);
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$isOver): ?string {
            return $node['type'] === 'start' || $isOver ? 'next' : null;
        });
        $space = (string) $folder->getWorkspace()->getId();
        $process = $templates->save($space, (string) $owner->getId(), [
            'name' => 'Bilan', 'nodes' => [
                self::node('start', 'start'), self::node('write', 'agent', ['agent_id' => 'a', 'prompt' => 'Écris']),
                self::node('end', 'end'),
            ],
            'edges' => [['from' => 'start', 'to' => 'write'], ['from' => 'write', 'to' => 'end']],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        $isOver = true;

        $runs->missionEnded(['id' => 'mission-2', 'workspace_id' => $space]);
        self::assertSame('active', $store->get($run['id'])['status'], 'another work moves nothing');
        $runs->missionEnded(['id' => 'mission-1', 'workspace_id' => $space]);
        self::assertSame('done', $store->get($run['id'])['status']);
    }

    /** 08/11: a phase late as a whole tells its « late_who » once, while a step of it still waits. */
    public function testALatePhaseIsToldOnce(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'start' => 'next',
            default => null,
        });
        $steps->method('followUp')->willReturn([]);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Reco',
            'nodes' => [
                self::node('start', 'start'),
                self::node('write', 'task', ['who' => ['type' => 'launcher'], 'phase' => 'Recommandation']),
                self::node('end', 'end'),
            ],
            'edges' => [['from' => 'start', 'to' => 'write'], ['from' => 'write', 'to' => 'end']],
            'phases' => [
                ['name' => 'recommandation', 'due_days' => 2, 'late_who' => ['type' => 'launcher']],
                ['name' => 'Nulle part', 'due_days' => 3],
            ],
        ]);
        self::assertSame([['name' => 'Recommandation', 'due_days' => 2, 'late_who' => ['type' => 'launcher', 'id' => null]]], $process['phases']);
        $steps->expects(self::once())->method('phaseLate');
        $run = $runs->launch($process['id'], $folder, $owner);
        $run = $runs->advance($run);
        $run['payload']['steps']['write']['started_at'] = time() - 3 * 86400;
        $run = $runs->advance($run);
        self::assertArrayHasKey('recommandation', $run['payload']['phases_told']);
        $runs->advance($run);
    }

    /** 08/11: « Ask » takes answers on the way; « If » after it decides with them. */
    public function testAnAskStepFeedsTheBlocksAfterIt(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturnCallback(static fn (array $run, array $node): array => $node['type'] === 'if'
            ? ['result' => ProcessSteps::decided($node['config'], (array) $run['payload']['answers'])]
            : []);
        $steps->method('outcome')->willReturnCallback(static fn (array $node, array $step): ?string => match ($node['type']) {
            'end' => 'end',
            'ask' => isset($step['filled']) ? 'next' : null,
            'if' => $step['result'],
            'task' => null,
            default => 'next',
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Brief',
            'nodes' => [
                self::node('start', 'start'),
                self::node('budget', 'ask', ['who' => ['type' => 'launcher'], 'questions' => [['label' => 'Budget validé', 'type' => 'yesno']]]),
                self::node('check', 'if', ['question' => 'Budget validé', 'op' => '=', 'value' => 'oui']),
                self::node('go', 'task'), self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'budget'], ['from' => 'budget', 'to' => 'check'],
                ['from' => 'check', 'to' => 'go', 'port' => 'yes'], ['from' => 'check', 'to' => 'end', 'port' => 'no'],
                ['from' => 'go', 'to' => 'end'],
            ],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['budget']['status']);
        try {
            $runs->fill($run, 'budget', $owner, []);
            self::fail('An answer is missing.');
        } catch (ValidationException $missing) {
            self::assertStringNotContainsString('launch', $missing->getMessage());
        }
        $run = $runs->fill($run, 'budget', $owner, ['budget validé' => 'yes']);
        // The block that gave it stays on the answer (28/12), not on what the screen reads.
        $answer = ['label' => 'Budget validé', 'type' => 'yesno', 'value' => 'yes'];
        self::assertSame([$answer + ['by' => 'budget']], $run['payload']['answers']);
        self::assertSame([$answer], $runs->view($run)['answers']);
        self::assertSame('active', $run['payload']['steps']['go']['status']);

        $this->expectException(ValidationException::class);
        ProcessTemplates::checked(['name' => 'P', 'nodes' => [self::node('start', 'start'), self::node('a', 'ask', ['who' => ['type' => 'launcher']]), self::node('end', 'end')], 'edges' => [['from' => 'start', 'to' => 'a'], ['from' => 'a', 'to' => 'end']]]);
    }

    /** Verrou 2 (07/12): what an Agent hands on feeds the blocks after it, like an answer given on the way. */
    public function testWhatAnAgentHandsOnFeedsTheBlocksAfterIt(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturnCallback(static fn (array $run, array $node): array => $node['type'] === 'if'
            ? ['result' => ProcessSteps::decided($node['config'], (array) $run['payload']['answers'])]
            : []);
        $steps->method('outcome')->willReturnCallback(static fn (array $node, array $step): ?string => match ($node['type']) {
            'end' => 'end',
            'if' => $step['result'],
            'task' => null,
            default => 'next',
        });
        $status = ['label' => 'Statut', 'type' => 'choice', 'options' => ['Gagné', 'Perdu']];
        $steps->method('handedOn')->willReturnCallback(static fn (array $node): array => $node['type'] === 'agent'
            ? [$status + ['value' => 'Perdu']]
            : []);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Qualification',
            'nodes' => [
                self::node('start', 'start'),
                self::node('qualify', 'agent', ['agent_id' => 'a', 'prompt' => 'Qualifie.', 'gives' => [$status]]),
                self::node('check', 'if', ['question' => 'Statut', 'op' => '=', 'value' => 'perdu']),
                self::node('lost', 'task'), self::node('won', 'task'), self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'qualify'], ['from' => 'qualify', 'to' => 'check'],
                ['from' => 'check', 'to' => 'lost', 'port' => 'yes'], ['from' => 'check', 'to' => 'won', 'port' => 'no'],
                ['from' => 'lost', 'to' => 'end'], ['from' => 'won', 'to' => 'end'],
            ],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame([$status + ['value' => 'Perdu', 'by' => 'qualify']], $run['payload']['answers']);
        self::assertSame('active', $run['payload']['steps']['lost']['status']);
        self::assertArrayNotHasKey('won', $run['payload']['steps']);

        // Without « rend », an « If » on what nobody gives is refused at saving.
        $this->expectException(ValidationException::class);
        $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Sans rendu',
            'nodes' => [
                self::node('start', 'start'), self::node('qualify', 'agent', ['agent_id' => 'a', 'prompt' => 'Qualifie.']),
                self::node('check', 'if', ['question' => 'Statut', 'op' => '=', 'value' => 'perdu']), self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'qualify'], ['from' => 'qualify', 'to' => 'check'],
                ['from' => 'check', 'to' => 'end', 'port' => 'yes'], ['from' => 'check', 'to' => 'end', 'port' => 'no'],
            ],
        ]);
    }

    /** Verrou 6 (08/12): a stopped step is tried again, or passed, instead of cancelling the whole process. */
    public function testAStoppedStepIsTriedAgainOrPassed(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $fails = true;
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step) use (&$fails): ?string {
            return match ($node['type']) {
                'end' => 'end',
                'task' => null,
                'agent' => isset($step['skipped']) ? 'next' : ($fails ? '!agent_failed' : 'next'),
                default => 'next',
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Reprise',
            'nodes' => [
                self::node('start', 'start'), self::node('write', 'agent', ['agent_id' => 'a', 'prompt' => 'Écris.']),
                self::node('call', 'task'), self::node('end', 'end'),
            ],
            'edges' => [['from' => 'start', 'to' => 'write'], ['from' => 'write', 'to' => 'call'], ['from' => 'call', 'to' => 'end']],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('blocked', $run['status']);
        // Still failing: tried again, it stops again.
        $run = $runs->unblock($run, 'write', $owner, true);
        self::assertSame('blocked', $run['status']);
        self::assertSame(2, $run['payload']['steps']['write']['count']);
        // It works the next time: the process goes on.
        $fails = false;
        $run = $runs->unblock($run, 'write', $owner, true);
        self::assertSame('active', $run['status']);
        self::assertSame('active', $run['payload']['steps']['call']['status']);

        // Passed: the process goes on its usual way, the step marked as skipped by whoever did it.
        $fails = true;
        $other = $runs->unblock($runs->launch($process['id'], $folder, $owner), 'write', $owner, false);
        self::assertSame('active', $other['status']);
        self::assertSame('done', $other['payload']['steps']['write']['status']);
        self::assertArrayHasKey('skipped', $other['payload']['steps']['write']);
        self::assertSame('active', $other['payload']['steps']['call']['status']);

        // A step that is not stopped cannot be.
        $this->expectException(ValidationException::class);
        $runs->unblock($other, 'call', $owner, true);
    }

    /** Verrou 6 (08/12): a step that cannot go on takes its « si échec » way when one is drawn. */
    public function testAFailedStepTakesItsFailureWay(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => match ($node['type']) {
            'end' => 'end',
            'task' => null,
            'agent' => '!agent_failed',
            default => 'next',
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Secours',
            'nodes' => [
                self::node('start', 'start'), self::node('write', 'agent', ['agent_id' => 'a', 'prompt' => 'Écris.']),
                self::node('send', 'task'), self::node('manual', 'task'), self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'write'], ['from' => 'write', 'to' => 'send'],
                ['from' => 'write', 'to' => 'manual', 'port' => 'failed'],
                ['from' => 'send', 'to' => 'end'], ['from' => 'manual', 'to' => 'end'],
            ],
        ]);

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('active', $run['status']);
        self::assertEquals(['status' => 'done', 'port' => 'failed', 'reason' => 'agent_failed'],
            array_intersect_key($run['payload']['steps']['write'], ['status' => 1, 'port' => 1, 'reason' => 1]));
        self::assertSame('active', $run['payload']['steps']['manual']['status']);
        self::assertArrayNotHasKey('send', $run['payload']['steps']);

        // Without the way, the run stops there, as before; an arrow « failed » never leaves an end.
        $this->expectException(ValidationException::class);
        $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Faux', 'nodes' => [self::node('start', 'start'), self::node('end', 'end'), self::node('t', 'task')],
            'edges' => [['from' => 'start', 'to' => 'end'], ['from' => 'end', 'to' => 't', 'port' => 'failed']],
        ]);
    }

    /** 08/11: a process that starts alone only in one folder, written by its path from the top. */
    public function testAProcessStartsAloneOnlyInItsFolder(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturn(null);
        $workspace = $folder->getWorkspace();
        $hr = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'RH', $owner);
        $jobs = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Fiches de poste', $owner))->setParent($hr);
        $folder->setParent($jobs);
        $workspaceId = (string) $workspace->getId();
        $simple = static fn (string $name, string $inside): array => [
            'name' => $name, 'starts' => ['event' => 'folder.document_added', 'in' => $inside],
            'nodes' => [self::node('start', 'start'), self::node('call', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'call'], ['from' => 'call', 'to' => 'end']],
        ];
        $wanted = $templates->save($workspaceId, (string) $owner->getId(), $simple('Fiche', ' rh / FICHES de poste /'));
        $templates->save($workspaceId, (string) $owner->getId(), $simple('Compta', 'Compta'));
        self::assertSame('rh / FICHES de poste', $wanted['starts']['in']);

        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $runs->startAlone($store->create('process_event', $workspaceId, (string) $owner->getId(), 'e1', [
            'type' => 'folder.document_added', 'folder_id' => (string) $folder->getId(),
        ]));
        $started = iterator_to_array($store->all(ProcessRuns::KIND, $workspaceId), false);
        self::assertSame([$wanted['id']], array_column(array_column($started, 'payload'), 'process_id'));
    }

    /**
     * 08/11: « For each » copies its blocks for each item of the list answered at launch, with the item in
     * their name: all at once, or one after the other; it goes on once they are all over.
     */
    public function testForEachRepeatsItsBlocksForEachItem(): void
    {
        foreach (['together' => 2, 'one_by_one' => 1] as $mode => $atOnce) {
            [$runs, $templates, $folder, $owner, $steps] = $this->engine();
            $done = [];
            $steps->method('start')->willReturn([]);
            $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$done): ?string {
                return match ($node['type']) {
                    'end' => 'end',
                    'task' => in_array($node['label'], $done, true) ? 'next' : null,
                    default => 'next',
                };
            });
            $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
                'name' => 'Entretiens', 'ask' => [['label' => 'Candidats', 'type' => 'text']],
                'nodes' => [
                    self::node('start', 'start'),
                    ['id' => 'each', 'type' => 'each', 'config' => ['list' => 'candidats', 'mode' => $mode]],
                    ['id' => 'call', 'type' => 'task', 'label' => 'Appeler {candidats}', 'config' => ['who' => ['type' => 'launcher']]],
                    self::node('end', 'end'),
                ],
                'edges' => [
                    ['from' => 'start', 'to' => 'each'], ['from' => 'each', 'to' => 'call', 'port' => 'next'],
                    ['from' => 'each', 'to' => 'end', 'port' => 'after'],
                ],
            ]);
            $run = $runs->launch($process['id'], $folder, $owner, answers: ['Candidats' => "Awa, Kofi\nAwa"]);
            $active = static fn (array $run): array => array_values(array_map(
                static fn (string $nodeId): string => $run['payload']['nodes'][$nodeId]['label'],
                array_keys(array_filter($run['payload']['steps'], static fn (array $step): bool => $step['status'] === 'active')),
            ));
            $this->assertSame(array_slice(['{candidats}', 'Appeler Awa', 'Appeler Kofi'], 0, 1 + $atOnce), $active($run), $mode);

            $done[] = 'Appeler Awa';
            $run = $runs->advance($run);
            $this->assertSame(['{candidats}', 'Appeler Kofi'], $active($run), $mode);
            $done[] = 'Appeler Kofi';
            $this->assertSame('done', $runs->advance($run)['status'], $mode);
        }
    }

    /** 08/11: « For each » goes on once so many items are over; the ones still open are closed. */
    public function testForEachGoesOnOnceEnoughAreOver(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $done = [];
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$done): ?string {
            return match ($node['type']) {
                'end' => 'end',
                'task' => in_array($node['label'], $done, true) ? 'next' : null,
                default => 'next',
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Entretiens', 'ask' => [['label' => 'Candidats', 'type' => 'text']],
            'nodes' => [
                self::node('start', 'start'),
                ['id' => 'each', 'type' => 'each', 'config' => ['list' => 'candidats', 'mode' => 'together', 'enough' => 2]],
                ['id' => 'call', 'type' => 'task', 'label' => 'Voir {candidats}', 'config' => ['who' => ['type' => 'launcher']]],
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'each'], ['from' => 'each', 'to' => 'call', 'port' => 'next'],
                ['from' => 'each', 'to' => 'end', 'port' => 'after'],
            ],
        ]);
        self::assertSame(2, $process['nodes'][1]['config']['enough']);
        $run = $runs->launch($process['id'], $folder, $owner, answers: ['Candidats' => 'Awa, Kofi, Ama']);
        $done[] = 'Voir Awa';
        $run = $runs->advance($run);
        self::assertSame('active', $run['status']);
        $done[] = 'Voir Kofi';
        $run = $runs->advance($run);
        self::assertSame('done', $run['status']);
        $statuses = [];
        foreach ($run['payload']['nodes'] as $nodeId => $node) {
            if (($node['each'] ?? '') === 'each') {
                $statuses[$node['label']] = $run['payload']['steps'][$nodeId]['status'];
            }
        }
        self::assertSame(['Voir Awa' => 'done', 'Voir Kofi' => 'done', 'Voir Ama' => 'skipped'], $statuses);
    }

    /**
     * 08/11: « Meeting » goes on once the folder gets a meeting transcribed, closing its task; a meeting held
     * elsewhere ends it by hand. « Document » waits for a document: a task closed without one stops it.
     */
    public function testMeetingAndDocumentEndWithTheFolderOrByHand(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $status = WorkFolderTaskStatus::TODO;
        $task = $this->createMock(WorkFolderTaskEntity::class);
        $task->method('getStatus')->willReturnCallback(static function () use (&$status): WorkFolderTaskStatus {
            return $status;
        });
        $task->expects($this->once())->method('setStatus')->with(WorkFolderTaskStatus::DONE)->willReturnSelf();
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        $steps = new ProcessSteps(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $step = ['started_at' => time() - 5, 'task_id' => '0190f0c4-3b1e-7c2a-9d3e-111111111111'];
        $meeting = self::node('brief', 'meeting', ['who' => ['type' => 'launcher']]);
        $document = self::node('signed', 'document', ['who' => ['type' => 'launcher']]);

        self::assertNull($steps->outcome($meeting, $step, [$folder]));
        $store->create('trigger_event', (string) $folder->getWorkspace()->getId(), (string) $owner->getId(), 'm1', [
            'type' => 'meeting.transcribed', 'folder_id' => (string) $folder->getId(), 'folders' => [(string) $folder->getId()],
        ]);
        self::assertNull($steps->outcome($document, $step, [$folder]));
        self::assertSame('next', $steps->outcome($meeting, $step, [$folder]));

        $status = WorkFolderTaskStatus::DONE;
        self::assertSame('!no_document', $steps->outcome($document, $step, [$folder]));
        self::assertSame('next', $steps->outcome($meeting, ['started_at' => time() + 60] + $step, [$folder]));
    }

    /** 08/11: a step added to one folder's run, before a step not reached yet; the model stays as drawn. */
    public function testAStepIsAddedToARunningFolderOnly(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $over = [];
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$over): ?string {
            return match (true) {
                $node['type'] === 'end' => 'end',
                $node['type'] === 'start', in_array($node['id'], $over, true) => 'next',
                default => null,
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Brief',
            'nodes' => [self::node('start', 'start'), self::node('brief', 'task'), self::node('end', 'end')],
            'edges' => [['from' => 'start', 'to' => 'brief'], ['from' => 'brief', 'to' => 'end']],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        $run = $runs->addStep($run, 'end', $owner, 'Appeler le client', true, 2);
        $added = array_values(array_filter($run['payload']['nodes'], static fn (array $node): bool => isset($node['added'])))[0];
        self::assertSame('Appeler le client', $added['label']);
        self::assertSame(['type' => 'user', 'id' => (string) $owner->getId()], $added['config']['who']);
        self::assertSame(2, $added['config']['due_days']);

        $over[] = 'brief';
        $run = $runs->advance($run);
        self::assertSame('active', $run['payload']['steps'][$added['id']]['status']);
        self::assertArrayNotHasKey('end', $run['payload']['steps']);
        self::assertCount(3, $templates->get($process['id'], (string) $folder->getWorkspace()->getId())['payload']['nodes']);

        $this->expectException(ValidationException::class);
        $runs->addStep($run, 'brief', $owner, 'Trop tard', true, 0);
    }

    /** 08/11: a step that opens when an event comes waits for it, then its work starts. */
    public function testAStepOpensWhenItsEventComes(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $came = false;
        $started = [];
        $steps->method('start')->willReturnCallback(static function (array $run, array $node) use (&$started): array {
            $started[] = $node['id'];

            return [];
        });
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step) use (&$came): ?string {
            if (isset($node['config']['when']) && !isset($step['opened'])) {
                return $came ? ProcessSteps::OPEN : null;
            }

            return match ($node['type']) {
                'end' => 'end',
                'start' => 'next',
                default => null,
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Devis',
            'nodes' => [
                self::node('start', 'start'),
                self::node('sign', 'task', ['who' => ['type' => 'launcher'], 'when' => 'folder.document_added']),
                self::node('end', 'end'),
            ],
            'edges' => [['from' => 'start', 'to' => 'sign'], ['from' => 'sign', 'to' => 'end']],
        ]);
        self::assertSame('folder.document_added', $process['nodes'][1]['config']['when']);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['sign']['status']);
        self::assertNotContains('sign', $started);

        $came = true;
        $run = $runs->advance($run);
        self::assertContains('sign', $started);
        self::assertArrayHasKey('opened', $run['payload']['steps']['sign']);
        self::assertSame('active', $run['payload']['steps']['sign']['status']);
    }

    /** 08/11: an optional step is skipped by hand; an on-demand one is left out unless asked for. */
    public function testOptionalAndOnDemandSteps(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step): ?string {
            if (isset($step['skipped']) || !empty($step['not_asked'])) {
                return 'next';
            }

            return match ($node['type']) {
                'end' => 'end',
                'start', 'milestone' => 'next',
                default => null,
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Arrivée',
            'nodes' => [
                self::node('start', 'start'),
                self::node('laptop', 'task', ['who' => ['type' => 'launcher'], 'optional' => true]),
                self::node('extra', 'task', ['who' => ['type' => 'launcher'], 'on_demand' => true]),
                self::node('mark', 'milestone'),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'laptop'], ['from' => 'laptop', 'to' => 'extra'],
                ['from' => 'extra', 'to' => 'mark'], ['from' => 'mark', 'to' => 'end'],
            ],
        ]);
        self::assertTrue($process['nodes'][1]['config']['optional']);
        self::assertTrue($process['nodes'][2]['config']['on_demand']);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertSame('active', $run['payload']['steps']['laptop']['status']);

        $asked = $runs->ask($run, 'extra', true);
        self::assertSame(['extra'], $asked['payload']['asked']);
        $run = $runs->ask($asked, 'extra', false);
        $run = $runs->skip($run, 'laptop', $owner);
        self::assertSame('done', $run['payload']['steps']['laptop']['status']);
        self::assertArrayHasKey('skipped', $run['payload']['steps']['laptop']);
        self::assertTrue($run['payload']['steps']['extra']['not_asked']);
        self::assertSame('done', $run['payload']['steps']['mark']['status']);
        self::assertSame('done', $run['status']);

        $this->expectException(ValidationException::class);
        $runs->skip($run, 'laptop', $owner);
    }

    /** 08/11: « Client presentation » goes on once a presentation of the folder is sent for review. */
    public function testTheClientPresentationGoesOnOnceSent(): void
    {
        $sent = $this->createMock(\ClientPresentation\Domain\Entities\ClientPresentationEntity::class);
        $sent->method('getMetadata')->willReturn(['review' => ['changed_at' => date(DATE_ATOM)]]);
        $presentations = [];
        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static function () use (&$presentations): array {
            return $presentations;
        });
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $task = $this->createMock(WorkFolderTaskEntity::class);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->expects(self::once())->method('setStatus')->with(WorkFolderTaskStatus::DONE);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        [$runs, , $folder] = $this->engine();
        $real = new ProcessSteps(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            (new \ReflectionProperty($runs, 'store'))->getValue($runs),
            $entityManager,
        );
        $present = ['type' => 'present', 'config' => []];
        $step = ['started_at' => time() - 60, 'task_ids' => ['01a1bc9c-97e2-713d-b85e-701071a28810']];
        self::assertNull($real->outcome($present, $step, [$folder]));
        $presentations = [$sent];
        self::assertSame('next', $real->outcome($present, $step, [$folder]));
    }

    /** 08/11: no answer from the client by the due date: the step goes on by the way written for it. */
    public function testTheClientSilenceGoesOnByTheWayWrittenForIt(): void
    {
        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        [$runs, , $folder] = $this->engine();
        $real = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            (new \ReflectionProperty($runs, 'store'))->getValue($runs),
            $entityManager,
        );
        $client = ['type' => 'client', 'config' => ['due_days' => 3, 'silent' => 'no']];
        self::assertNull($real->outcome($client, ['started_at' => time() - 86400], [$folder]));
        self::assertSame(
            ProcessSteps::SILENT . 'no',
            $real->outcome($client, ['started_at' => time() - 4 * 86400], [$folder]),
        );
        $waiting = ['type' => 'client', 'config' => ['due_days' => 3]];
        self::assertNull($real->outcome($waiting, ['started_at' => time() - 4 * 86400], [$folder]));

        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): string => match ($node['type']) {
            'end' => 'end',
            'client' => ProcessSteps::SILENT . 'no',
            default => 'next',
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Offre',
            'nodes' => [
                self::node('start', 'start'), self::node('review', 'client', ['due_days' => 3, 'silent' => 'no']),
                self::node('won', 'end'), self::node('lost', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'review'], ['from' => 'review', 'to' => 'won', 'port' => 'yes'],
                ['from' => 'review', 'to' => 'lost', 'port' => 'no'],
            ],
        ]);
        self::assertSame(['due_days' => 3, 'silent' => 'no'], $process['nodes'][1]['config']);
        $run = $runs->launch($process['id'], $folder, $owner);
        self::assertTrue($run['payload']['steps']['review']['silent']);
        self::assertSame('no', $run['payload']['steps']['review']['port']);
        self::assertSame('done', $run['payload']['steps']['lost']['status']);
    }

    /** 08/11: the client's answer received outside Portia, noted on the step, moves it on by yes or no. */
    public function testTheClientAnswerNotedByHandMovesTheStepOn(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step): ?string {
            return match ($node['type']) {
                'end' => 'end',
                'client' => $step['answer']['port'] ?? null,
                default => 'next',
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Offre',
            'nodes' => [self::node('start', 'start'), self::node('review', 'client'), self::node('won', 'end'), self::node('lost', 'end')],
            'edges' => [
                ['from' => 'start', 'to' => 'review'], ['from' => 'review', 'to' => 'won', 'port' => 'yes'],
                ['from' => 'review', 'to' => 'lost', 'port' => 'no'],
            ],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        $this->assertSame('active', $run['payload']['steps']['review']['status']);

        // 11/11: a refusal is noted only when the process draws its way.
        try {
            $runs->clientAnswered($run, 'review', $owner, 'refused', '');
            self::fail('A refusal was noted without a way for it.');
        } catch (ValidationException) {
        }
        $run = $runs->clientAnswered($run, 'review', $owner, 'no', ' Trop cher ');
        $this->assertSame('no', $run['payload']['steps']['review']['port']);
        $this->assertSame('Trop cher', $run['payload']['steps']['review']['answer']['note']);
        $this->assertSame('done', $run['payload']['steps']['lost']['status']);

        $this->expectException(ValidationException::class);
        $runs->clientAnswered($run, 'review', $owner, 'yes', '');
    }

    /** 11/11: the client's third answer, a refusal, goes its own way. */
    public function testTheClientRefusalGoesItsOwnWay(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn([]);
        $steps->method('outcome')->willReturnCallback(static function (array $node, array $step): ?string {
            return match ($node['type']) {
                'end' => 'end',
                'client' => $step['answer']['port'] ?? null,
                default => 'next',
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), [
            'name' => 'Offre',
            'nodes' => [
                self::node('start', 'start'), self::node('review', 'client'), self::node('won', 'end'),
                self::node('again', 'end'), self::node('lost', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'review'], ['from' => 'review', 'to' => 'won', 'port' => 'yes'],
                ['from' => 'review', 'to' => 'again', 'port' => 'no'],
                ['from' => 'review', 'to' => 'lost', 'port' => 'refused'],
            ],
        ]);
        $run = $runs->launch($process['id'], $folder, $owner);
        $run = $runs->clientAnswered($run, 'review', $owner, 'refused', 'Pas de budget');

        $this->assertSame('refused', $run['payload']['steps']['review']['port']);
        $this->assertSame('done', $run['payload']['steps']['lost']['status']);
        $this->assertArrayNotHasKey('again', $run['payload']['steps']);
    }

    /** The real steps, on the engine's store, with these people and notices. */
    private function steps(ProcessRuns $runs, TaskAssignee $assignees, ?TaskNotices $notices = null): ProcessSteps
    {
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnSelf();

        return new ProcessSteps(
            $tasks,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $notices ?? $this->createMock(TaskNotices::class),
            (new \ReflectionProperty($runs, 'store'))->getValue($runs),
            $this->createMock(EntityManagerInterface::class),
        );
    }

    /**
     * Lot 11.1 of « Projets »: a workflow is launched and followed from the Chat, in the conversation's project,
     * and keeps its conversation; a conversation in no project launches nothing.
     */
    public function testTheChatLaunchesAWorkflowInItsConversationsProject(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        // The brief waits for its task: the run stays under way.
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $workspace = $folder->getWorkspace();
        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), self::drawing());
        $tool = new \AgentWork\Infrastructure\Chat\WorkflowTool($runs, $templates);
        $conversation = new \Ai\Domain\Entities\ConversationEntity($workspace, $owner);
        $call = static fn (array $params): array => json_decode((string) $tool->call($conversation, $workspace, $owner, null, $params)->content, true);

        $refused = $call(['action' => 'launch', 'process_id' => $process['id']]);
        self::assertStringContainsString('no project', $refused['error']);

        // « Launch » pressed on a process (29/12): the Chat knows which one, turns later too, whatever its name.
        [$model, $free] = [new \Ai\Domain\ValueObjects\Model('chat-v1'), new \Billing\Domain\ValueObjects\CreditCount(0)];
        $say = static fn (string $text): \Ai\Domain\ValueObjects\Content => new \Ai\Domain\ValueObjects\Content($text);
        $pressed = \Ai\Domain\Entities\MessageEntity::userMessage($conversation, $say('Launch'), $owner, $model, $free);
        self::assertStringNotContainsString('launch that very one', (string) $tool->getSystemInstructions($pressed));
        $pressed->addMeta('process_launch', $process['id']);
        $answer = \Ai\Domain\Entities\MessageEntity::assistantMessage($conversation, $say('For whom?'), $pressed, $free, $model);
        $next = \Ai\Domain\Entities\MessageEntity::userMessage($conversation, $say('Kodjo'), $owner, $model, $free, $answer);
        self::assertStringContainsString("process_id {$process['id']}: launch that very one", (string) $tool->getSystemInstructions($next));

        $conversation->setWorkFolder($folder);
        self::assertSame(['Brief'], array_column($call(['action' => 'list'])['workflows'], 'name'));
        $launched = $call(['action' => 'launch', 'process_id' => $process['id']]);

        self::assertSame('launched', $launched['status']);
        self::assertSame((string) $folder->getId(), $launched['run']['folder_id']);
        $run = $runs->get($launched['run']['id'], (string) $workspace->getId());
        self::assertSame((string) $conversation->getId(), $runs->view($run)['conversation_id']);
        self::assertSame('Brief', $call(['action' => 'status'])['runs'][0]['name']);

        $stopped = $call(['action' => 'stop', 'run_id' => $launched['run']['id']]);
        self::assertSame('stopped', $stopped['status']);
    }

    /** Essai 17/12: what the person says in the conversation answers the steps that ask, hand out or present. */
    public function testTheChatAnswersTheStepsThatHadOnlyAForm(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('start')->willReturn(['task_id' => '00000000-0000-0000-0000-000000000001', 'assignee' => (string) $owner->getId()]);
        $steps->method('outcome')->willReturnCallback(static fn (array $node, array $step): ?string => match ($node['type']) {
            'start' => 'next', 'end' => 'end',
            'ask' => isset($step['filled']) ? 'next' : null,
            'share' => isset($step['shared']) ? 'next' : null,
            'present' => isset($step['presented']) ? 'next' : null,
            default => null,
        });
        $workspace = $folder->getWorkspace();
        $process = $templates->save((string) $workspace->getId(), (string) $owner->getId(), [
            'name' => 'Reco',
            'nodes' => [
                self::node('start', 'start'),
                self::node('budget', 'ask', ['who' => ['type' => 'launcher'], 'questions' => [['label' => 'Budget validé', 'type' => 'yesno'], ['label' => 'Client', 'type' => 'text']]]),
                self::node('split', 'share', ['who' => ['type' => 'launcher']]),
                self::node('check', 'task', ['who' => ['type' => 'launcher']]), self::node('end', 'end'),
            ],
            'edges' => [['from' => 'start', 'to' => 'budget'], ['from' => 'budget', 'to' => 'split'], ['from' => 'split', 'to' => 'check'], ['from' => 'check', 'to' => 'end']],
        ]);
        $tool = new \AgentWork\Infrastructure\Chat\WorkflowTool($runs, $templates);
        $conversation = new \Ai\Domain\Entities\ConversationEntity($workspace, $owner);
        $conversation->setWorkFolder($folder);
        $call = static fn (array $params): array => json_decode((string) $tool->call($conversation, $workspace, $owner, null, $params)->content, true);

        $task = $this->createMock(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class);
        $people = [['id' => (string) $owner->getId(), 'name' => 'Awa Koné'], ['id' => 'other', 'name' => 'Awa Diallo']];
        $task->method('getMetadata')->willReturn(['process_candidates' => $people]);
        $task->method('getStatus')->willReturn(WorkFolderTaskStatus::TODO);
        $task->method('getAssignee')->willReturn($owner);
        $task->method('setStatus')->willReturnSelf();
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        (new \ReflectionProperty($runs, 'tasks'))->setValue($runs, $tasks);
        $launched = $call(['action' => 'launch', 'process_id' => $process['id']]);
        self::assertArrayHasKey('active_steps', $launched, (string) json_encode($launched));
        self::assertSame(['Budget validé', 'Client'], array_column($launched['active_steps'][0]['questions'], 'label'));
        self::assertArrayHasKey('error', $call(['action' => 'answer_step', 'step_id' => 'budget', 'answer' => 'done', 'values' => ['Budget validé' => 'oui']]));
        $filled = $call(['action' => 'answer_step', 'step_id' => 'budget', 'answer' => 'done', 'values' => ['Budget validé' => 'oui', 'Client' => 'Savana']]);
        self::assertSame(['Budget validé' => 'yes', 'Client' => 'Savana'], $filled['known_answers'] ?? json_encode($filled));

        $run = $runs->get($launched['run']['id'], (string) $workspace->getId());
        $run['payload']['steps']['split']['candidates'] = $people;
        (new \ReflectionProperty($runs, 'store'))->getValue($runs)->save($run);

        $hand = static fn (string $person): array => $call(['action' => 'answer_step', 'step_id' => 'split', 'answer' => 'done', 'wait' => false, 'tasks' => [['title' => 'Créas', 'person' => $person]]]);
        self::assertStringContainsString('Awa Diallo', $hand('Awa')['error'], 'Two people bear this name: never guessed.');
        $shared = $hand('koné');
        self::assertStringContainsString('starts now', $shared['note'] ?? '', json_encode($shared));
        $run = $runs->get($launched['run']['id'], (string) $workspace->getId());
        self::assertSame('active', $run['payload']['steps']['check']['status'], 'What follows starts beside the tasks.');
        self::assertSame('active', $run['status']);
    }

    /**
     * Lot 11.2 of « Projets »: the mail an approval shows rides on its step for whoever it waits for, so the Chat's
     * « À vous » sends it as the task card does; another reader never sees it.
     */
    public function testTheMailOfAnApprovalRidesOnItsStepForWhoeverItWaitsFor(): void
    {
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        [$runs, , $folder, $owner, , $store] = $this->engine($tasks);
        $workspace = $folder->getWorkspace();
        $mail = ['to' => 'mira@example.com', 'subject' => 'Votre devis', 'body' => 'Bonjour'];
        $task = new \WorkFolder\Domain\Entities\WorkFolderTaskEntity($folder, 'Envoyer le devis', Fixtures::document($workspace, $owner, 'Devis'), $owner);
        $task->setMetadata(['process_mail' => $mail]);
        $tasks->method('ofId')->willReturn($task);
        $store->create(ProcessRuns::KIND, (string) $workspace->getId(), (string) $owner->getId(), 'run-mail', [
            'process_id' => 'p', 'name' => 'Devis', 'folder_id' => (string) $folder->getId(), 'task_folder_id' => (string) $folder->getId(),
            'launcher_id' => (string) $owner->getId(), 'nodes' => ['send' => ['id' => 'send', 'type' => 'approval', 'label' => 'Envoyer']],
            'edges' => [], 'steps' => ['send' => ['status' => 'active', 'task_id' => (string) $task->getId(), 'assignee' => (string) $owner->getId()]],
            'history' => [], 'started_at' => 1,
        ], (string) $folder->getId(), 'active');

        self::assertSame($mail, ((array) $runs->ofFolder($folder, $owner)[0]['steps'])['send']['mail']);
        [$other] = Fixtures::userAndWorkspace();
        self::assertArrayNotHasKey('mail', ((array) $runs->ofFolder($folder, $other)[0]['steps'])['send']);
        self::assertArrayNotHasKey('mail', ((array) $runs->ofFolder($folder)[0]['steps'])['send']);
    }

    /** Lot 11.3 of « Projets »: the Chat's home lists the runs under way I launched or that wait for me, no other. */
    public function testMyRunsAreThoseILaunchedOrThatWaitForMe(): void
    {
        [$runs, , $folder, $owner, , $store] = $this->engine();
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $run = static fn (string $key, string $status, string $launcher, array $steps): array => $store->create(
            ProcessRuns::KIND, $workspaceId, $launcher, $key,
            ['process_id' => 'p', 'name' => $key, 'folder_id' => 'f', 'launcher_id' => $launcher, 'steps' => $steps],
            'f', $status,
        );
        $run('launched', 'active', 'me', []);
        $run('waits', 'active', 'bob', ['v' => ['status' => 'active', 'assignee' => 'bob', 'assignees' => ['bob', 'me']]]);
        $run('others', 'active', 'bob', ['v' => ['status' => 'active', 'assignee' => 'bob']]);
        $run('over', 'done', 'me', []);

        self::assertEqualsCanonicalizing(['launched', 'waits'], array_map(
            static fn (array $one): string => $one['payload']['name'],
            $runs->mine($workspaceId, 'me'),
        ));
        self::assertFalse(ProcessRuns::waitsFor(['status' => 'blocked', 'payload' => ['steps' => ['v' => ['status' => 'active', 'assignee' => 'me']]]], 'me'));
    }

    /**
     * Lot 11.4 of « Projets »: a workflow is followed in the Chat. Launched without a conversation (a Routine, an event
     * of the project), it opens its own in its project; launched from the Chat, it opens none.
     */
    public function testAWorkflowLaunchedWithoutAConversationOpensItsOwn(): void
    {
        $threads = $this->createMock(\AgentWork\Infrastructure\Chat\WorkflowThread::class);
        [$runs, $templates, $folder, $owner, $steps] = $this->engine(null, $threads);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $threads->expects(self::once())->method('open')
            ->with(self::isType('string'), 'Brief', $folder, $owner)
            ->willReturn('conversation-1');

        $alone = $runs->launch($process['id'], $folder, $owner, alone: true);
        $fromChat = $runs->launch($process['id'], $folder, $owner, conversationId: 'chat-1');

        self::assertSame('conversation-1', $runs->view($alone)['conversation_id']);
        self::assertSame('chat-1', $runs->view($fromChat)['conversation_id']);
    }

    /**
     * A decision given ahead (18/12): when its step opens, the hand-off offers the person's own answer first,
     * to confirm in one click, before the task.
     */
    public function testADecisionSaidAheadIsOfferedToConfirmFirst(): void
    {
        $threads = $this->createMock(\AgentWork\Infrastructure\Chat\WorkflowThread::class);
        [$runs, $templates, $folder, $owner, $steps] = $this->engine(null, $threads);
        $briefDone = false;
        $steps->method('outcome')->willReturnCallback(
            static function (array $node) use (&$briefDone): ?string {
                return $node['type'] === 'start' || ($briefDone && $node['id'] === 'brief') ? 'next' : null;
            },
        );
        $steps->method('start')->willReturn(['task_id' => 'task-1']);
        $drawing = ['name' => 'Brief', 'nodes' => [
            self::node('start', 'start'), self::node('brief', 'task'),
            self::node('team', 'task'), self::node('end', 'end'),
        ], 'edges' => [
            ['from' => 'start', 'to' => 'brief'], ['from' => 'brief', 'to' => 'team'],
            ['from' => 'team', 'to' => 'end'],
        ]];
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), $drawing);
        $threads->method('composeColleagueHandoff')->willReturn([
            'message' => 'Vous aviez dit 360.', 'helper_label' => 'Confirmer : 360',
            'helper_prompt' => 'Type 360.', 'confirm' => true,
        ]);
        $offered = [];
        $threads->method('note')->willReturnCallback(
            static function (string $id, string $text, array $followUps = []) use (&$offered): void {
                $offered = $followUps === [] ? $offered : $followUps;
            },
        );

        $run = $runs->launch($process['id'], $folder, $owner, conversationId: 'chat-1');
        $briefDone = true;
        $runs->advance($run);

        self::assertSame(['prompt', 'open_task'], array_column($offered, 'kind'));
        self::assertSame([true, false], array_column($offered, 'primary'));
        self::assertSame('Confirmer : 360', $offered[0]['label']);
    }

    /** The Agent's own card holds its answer: only Portia speaks after it, once, with no copy of its files (audit 22/12). */
    public function testAfterAnAgentOnlyPortiaSaysWhatFollows(): void
    {
        $threads = $this->createMock(\AgentWork\Infrastructure\Chat\WorkflowThread::class);
        [$runs, $templates, $folder, $owner, $steps] = $this->engine(null, $threads);
        $agentDone = false;
        $steps->method('outcome')->willReturnCallback(
            static function (array $node) use (&$agentDone): ?string {
                return $node['type'] === 'start' || ($agentDone && $node['id'] === 'read') ? 'next' : null;
            },
        );
        $steps->method('start')->willReturnCallback(static fn (array $run, array $node): array => $node['type'] === 'agent' ? ['mission_id' => 'mission-1'] : ['task_id' => 'task-1']);
        $steps->method('missionReport')->willReturn(['agent_name' => 'Awa', 'summary' => 'Brief complet.', 'deliverables' => [['id' => 'd1', 'title' => 'Note']]]);
        $told = [];
        $threads->method('composeColleagueHandoff')->willReturnCallback(static function (string $id, array $context) use (&$told): ?array {
            $told[] = $context['report_summary'] ?? '';
            return null;
        });
        $drawing = ['name' => 'Brief', 'nodes' => [
            self::node('start', 'start'), self::node('read', 'agent', ['agent_id' => 'a', 'prompt' => 'Lis le brief.']),
            self::node('team', 'task'), self::node('end', 'end'),
        ], 'edges' => [
            ['from' => 'start', 'to' => 'read'], ['from' => 'read', 'to' => 'team'], ['from' => 'team', 'to' => 'end'],
        ]];
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), $drawing);
        $threads->expects(self::once())->method('agentCard');
        $said = [];
        $threads->method('note')->willReturnCallback(
            static function (string $id, string $text, array $followUps = [], array $deliverables = [], ?array $speaker = null) use (&$said): void {
                $said[] = [$deliverables, $speaker];
            },
        );

        $run = $runs->launch($process['id'], $folder, $owner, conversationId: 'chat-1');
        $agentDone = true;
        $runs->advance($run);

        self::assertSame([[[], null]], $said);
        self::assertSame(['Brief complet.'], $told);
    }

    /** Someone who did not launch a process follows it in a conversation of their own, made once (20/11). */
    public function testWhoeverDidNotLaunchFollowsInTheirOwnConversation(): void
    {
        $threads = $this->createMock(\AgentWork\Infrastructure\Chat\WorkflowThread::class);
        [$runs, $templates, $folder, $owner, $steps] = $this->engine(null, $threads);
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());
        $run = $runs->launch($process['id'], $folder, $owner, conversationId: 'chat-1');
        [$awa] = Fixtures::userAndWorkspace();

        $kept = [];
        $threads->method('isOf')->willReturnCallback(static function (string $id, $person) use (&$kept): bool {
            return in_array($id, $kept, true);
        });
        $threads->expects(self::exactly(2))->method('open')
            ->with($run['id'], 'Brief', $folder, $awa)
            ->willReturnOnConsecutiveCalls('awa-1', 'awa-2');

        self::assertSame('chat-1', $runs->threadFor($run, $owner), 'the launcher keeps the conversation it came from');
        self::assertSame('awa-1', $runs->threadFor($run, $awa));
        $kept = ['awa-1'];
        self::assertSame('awa-1', $runs->threadFor($run, $awa), 'kept for the next time');
        // Deleted by Awa: a new one, kept in its place.
        $kept = [];
        self::assertSame('awa-2', $runs->threadFor($run, $awa));
        $kept = ['awa-2'];
        self::assertSame('awa-2', $runs->threadFor($run, $awa));
    }

    private function engine(?WorkFolderTaskRepositoryInterface $tasks = null, ?\AgentWork\Infrastructure\Chat\WorkflowThread $threads = null): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site', $owner);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($owner);
        $steps = $this->createMock(ProcessSteps::class);
        $templates = new ProcessTemplates($store);
        $runs = new ProcessRuns(
            $store,
            $templates,
            $steps,
            $folders,
            $this->createMock(WorkFolderService::class),
            $users,
            $tasks ?? $this->createMock(WorkFolderTaskRepositoryInterface::class),
            threads: $threads,
        );

        return [$runs, $templates, $folder, $owner, $steps, $store];
    }

    /** Start → brief (a task) → check (an approval): yes → end, no → back to the brief. */
    private static function drawing(): array
    {
        return [
            'name' => 'Brief',
            'nodes' => [
                self::node('start', 'start'),
                self::node('brief', 'task'),
                self::node('check', 'approval'),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'brief'],
                ['from' => 'brief', 'to' => 'check'],
                ['from' => 'check', 'to' => 'end', 'port' => 'yes'],
                ['from' => 'check', 'to' => 'brief', 'port' => 'no'],
            ],
        ];
    }

    private static function node(string $nodeId, string $type, ?array $config = null): array
    {
        $config ??= in_array($type, ['task', 'approval'], true) ? ['who' => ['type' => 'launcher']] : [];

        return ['id' => $nodeId, 'type' => $type, 'label' => ucfirst($nodeId), 'config' => $config];
    }
}
