<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\RoutineEvents;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{Content, Model, Title};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\UpdateWorkFolderTaskRequestHandler;
use Presentation\Validation\{ValidationException, Validator};
use Tests\Support\InMemoryWorkFolderTaskRepository;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessRuns, ProcessSteps, ProcessTemplates, TaskNotices};
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\{WorkFolderTaskStatus, WorkFolderType};
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Fix #3: everything a process waits for from a person appears in My tasks:
 * client answers (with yes / no / changes buttons + note), events, meetings, and documents.
 */
final class ProcessWaitTasksTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $launcher;
    private UserEntity $follower;
    private WorkspaceEntity $workspace;
    private WorkFolderEntity $folder;
    /** @var array<string, WorkFolderTaskEntity> */
    private array $tasks = [];
    /** @var array<string, DocumentEntity> */
    private array $pages = [];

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
        $this->follower = new UserEntity(new Email('koffi@example.test'), new FirstName('Koffi'), new LastName('Mensah'));
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Prospect Baoulé', $this->launcher);
        $this->tasks = [];
        $this->pages = [];
    }

    private function pages(): LibraryItemRepositoryInterface
    {
        $pages = $this->createMock(LibraryItemRepositoryInterface::class);
        $pages->method('ofId')->willReturnCallback(
            fn ($id): DocumentEntity => $this->pages[(string) $id] ?? throw new \RuntimeException('no page'),
        );

        return $pages;
    }

    private function engine(): array
    {
        $taskRepo = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $taskRepo->method('add')->willReturnCallback(function (WorkFolderTaskEntity $task) use ($taskRepo): WorkFolderTaskRepositoryInterface {
            $this->tasks[(string) $task->getId()] = $task;
            return $taskRepo;
        });
        $taskRepo->method('ofId')->willReturnCallback(function ($id): WorkFolderTaskEntity {
            return $this->tasks[(string) $id] ?? throw new \RuntimeException('task not found: ' . $id);
        });
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$this->launcher, $this->follower]);
        $assignees->method('canBeAssigned')->willReturn(true);
        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(static fn ($person, callable $line): string => (string) $line());

        $steps = new ProcessSteps(
            $taskRepo,
            $this->pages(),
            $assignees,
            $notices,
            $this->store,
            $this->createMock(EntityManagerInterface::class),
        );
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($this->folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturnCallback(fn ($id) => (string) $id === (string) $this->follower->getId() ? $this->follower : $this->launcher);
        $templates = new ProcessTemplates($this->store);
        $runs = new ProcessRuns($this->store, $templates, $steps, $folders, $this->createMock(WorkFolderService::class), $users, $taskRepo);

        return [$runs, $templates];
    }

    public function testClientWaitStepCreatesTaskForFollowerAndClosesItWhenAnswered(): void
    {
        [$runs, $templates] = $this->engine();
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();
        $followerId = (string) $this->follower->getId();

        $process = $templates->save($ws, $launcherId, [
            'name' => 'Suivi prospect',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'call', 'type' => 'task', 'label' => 'Call budget', 'config' => ['who' => ['type' => 'user', 'id' => $followerId], 'due_days' => 0]],
                ['id' => 'reply', 'type' => 'client', 'label' => 'Réponse du prospect', 'config' => ['from' => 'le prospect']],
                ['id' => 'won', 'type' => 'end', 'label' => 'Gagné', 'config' => []],
                ['id' => 'revise', 'type' => 'end', 'label' => 'Revoir', 'config' => []],
                ['id' => 'lost', 'type' => 'end', 'label' => 'Perdu', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'call', 'port' => 'next'],
                ['from' => 'call', 'to' => 'reply', 'port' => 'next'],
                ['from' => 'reply', 'to' => 'won', 'port' => 'yes'],
                ['from' => 'reply', 'to' => 'revise', 'port' => 'no'],
                ['from' => 'reply', 'to' => 'lost', 'port' => 'refused'],
            ],
        ]);

        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $callTaskId = $run['payload']['steps']['call']['task_id'];
        $this->tasks[$callTaskId]->setStatus(WorkFolderTaskStatus::DONE);
        $run = $runs->advance($run);

        $replyStep = $run['payload']['steps']['reply'] ?? [];
        self::assertSame('active', $replyStep['status']);
        self::assertNotEmpty($replyStep['task_id'] ?? null, 'Client wait step must create a task in My tasks');
        self::assertSame($followerId, $replyStep['assignee'], 'Task goes to the person following the client (incoming step assignee)');

        $clientTask = $this->tasks[$replyStep['task_id']];
        self::assertSame('client', $clientTask->getMetadata()['process_kind']);
        self::assertSame('le prospect', $clientTask->getMetadata()['process_client']['from']);
        self::assertTrue($clientTask->getMetadata()['process_client']['can_refuse']);

        // Answering closes the task as DONE and advances the run along the chosen port.
        $done = $runs->clientAnswered($run, 'reply', $this->follower, 'yes', 'Budget accepté par téléphone');
        self::assertSame('done', $done['status']);
        self::assertSame('yes', $done['payload']['steps']['reply']['port']);
        self::assertSame('Budget accepté par téléphone', $done['payload']['steps']['reply']['answer']['note']);
        self::assertSame(WorkFolderTaskStatus::DONE, $clientTask->getStatus());
    }

    public function testEventWaitStepCreatesTaskInMyTasksAndClosesWhenEventArrives(): void
    {
        [$runs, $templates] = $this->engine();
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();

        $process = $templates->save($ws, $launcherId, [
            'name' => 'Attente document',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'w', 'type' => 'wait', 'label' => 'Attendre le brief', 'config' => ['event' => RoutineEvents::FOLDER_DOCUMENT]],
                ['id' => 'e', 'type' => 'end', 'label' => 'Fin', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'w', 'port' => 'next'],
                ['from' => 'w', 'to' => 'e', 'port' => 'next'],
            ],
        ]);

        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $waitStep = $run['payload']['steps']['w'] ?? [];
        self::assertSame('active', $waitStep['status']);
        self::assertNotEmpty($waitStep['task_id'] ?? null, 'Event wait step must create a task in My tasks');
        $waitTask = $this->tasks[$waitStep['task_id']];
        self::assertSame('wait', $waitTask->getMetadata()['process_kind']);
        self::assertSame(RoutineEvents::FOLDER_DOCUMENT, $waitTask->getMetadata()['process_wait_event']);

        // When the awaited document event arrives in the folder, the wait step finishes and its task closes as DONE.
        $this->store->create('trigger_event', $ws, $launcherId, 'evt-doc', [
            'type' => RoutineEvents::FOLDER_DOCUMENT,
            'folders' => [(string) $this->folder->getId()],
            'source' => ['id' => 'doc-123'],
        ], null, 'done');

        $after = $runs->advance($run);
        self::assertSame('done', $after['status']);
        self::assertSame(WorkFolderTaskStatus::DONE, $waitTask->getStatus());
    }

    public function testMeetingAndDocumentTasksCarryTheirWaitMetadata(): void
    {
        [$runs, $templates] = $this->engine();
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();
        $followerId = (string) $this->follower->getId();

        $process = $templates->save($ws, $launcherId, [
            'name' => 'Réunion et doc',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'm', 'type' => 'meeting', 'label' => 'Brainstorm', 'config' => ['who' => ['type' => 'user', 'id' => $followerId], 'meet' => ['days' => 2, 'hour' => 14]]],
                ['id' => 'd', 'type' => 'document', 'label' => 'Le brief', 'config' => ['who' => ['type' => 'user', 'id' => $followerId]]],
                ['id' => 'e', 'type' => 'end', 'label' => 'Fin', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'm', 'port' => 'next'],
                ['from' => 'm', 'to' => 'd', 'port' => 'next'],
                ['from' => 'd', 'to' => 'e', 'port' => 'next'],
            ],
        ]);

        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $meetingTask = $this->tasks[$run['payload']['steps']['m']['task_id']];
        self::assertSame('meeting', $meetingTask->getMetadata()['process_kind']);
        self::assertIsInt($meetingTask->getMetadata()['process_meet_at'] ?? null);

        $meetingTask->setStatus(WorkFolderTaskStatus::DONE);
        $run = $runs->advance($run);
        $docTask = $this->tasks[$run['payload']['steps']['d']['task_id']];
        self::assertSame('document', $docTask->getMetadata()['process_kind']);
        self::assertTrue($docTask->getMetadata()['process_awaits_document'] ?? false);
    }

    public function testClientWaitStepHonorsRemindWhoOverPrecedingSingleAssignee(): void
    {
        [$runs, $templates] = $this->engine();
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();
        $followerId = (string) $this->follower->getId();

        $process = $templates->save($ws, $launcherId, [
            'name' => 'Relance client',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'prep', 'type' => 'task', 'label' => 'Préparer', 'config' => ['who' => ['type' => 'user', 'id' => $launcherId], 'due_days' => 0]],
                [
                    'id' => 'reply',
                    'type' => 'client',
                    'label' => 'Réponse du prospect',
                    'config' => ['from' => 'le prospect', 'remind_days' => 7, 'remind_who' => ['type' => 'user', 'id' => $followerId]],
                ],
                ['id' => 'won', 'type' => 'end', 'label' => 'Gagné', 'config' => []],
                ['id' => 'lost', 'type' => 'end', 'label' => 'Perdu', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'prep', 'port' => 'next'],
                ['from' => 'prep', 'to' => 'reply', 'port' => 'next'],
                ['from' => 'reply', 'to' => 'won', 'port' => 'yes'],
                ['from' => 'reply', 'to' => 'lost', 'port' => 'no'],
            ],
        ]);

        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $this->tasks[$run['payload']['steps']['prep']['task_id']]->setStatus(WorkFolderTaskStatus::DONE);
        $run = $runs->advance($run);

        $replyStep = $run['payload']['steps']['reply'] ?? [];
        self::assertSame('active', $replyStep['status']);
        self::assertSame($followerId, $replyStep['assignee'], 'Client wait step must honor remind_who so whoever follows up receives the task');
    }

    /** 11/12: a page just created in the Editor is blank; the step waits until something is written in it. */
    public function testDocumentStepWaitsForAPageWithTextAndNamesIt(): void
    {
        [$runs, $templates] = $this->engine();
        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();

        $process = $templates->save($ws, $launcherId, [
            'name' => 'Brief',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'd', 'type' => 'document', 'label' => 'Le brief', 'config' => ['who' => ['type' => 'user', 'id' => $launcherId]]],
                ['id' => 'e', 'type' => 'end', 'label' => 'Fin', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'd', 'port' => 'next'],
                ['from' => 'd', 'to' => 'e', 'port' => 'next'],
            ],
        ]);
        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $task = $this->tasks[$run['payload']['steps']['d']['task_id']];

        $page = new DocumentEntity($this->workspace, $this->launcher, new Model(null), new Title(null));
        $page->setContent(new Content(''));
        $this->pages[(string) $page->getId()] = $page;
        $this->store->create('trigger_event', $ws, $launcherId, 'evt-page', [
            'type' => RoutineEvents::FOLDER_DOCUMENT,
            'folders' => [(string) $this->folder->getId()],
            'source' => ['id' => (string) $page->getId()],
        ], null, 'done');

        $run = $runs->advance($run);
        self::assertSame('active', $run['payload']['steps']['d']['status'], 'A blank page is no document yet');
        self::assertNotSame(WorkFolderTaskStatus::DONE, $task->getStatus());

        $page->setContent(new Content("<p>Brief du client</p>"));
        $run = $runs->advance($run);
        self::assertSame('done', $run['status']);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());
        self::assertSame('Le brief', $page->getTitle()->value);
    }

    /** 11/12: the document a step made from a model is not ticked done while it says nothing. */
    public function testATemplateDocumentStepIsNotDoneOnABlankPage(): void
    {
        $page = new DocumentEntity($this->workspace, $this->launcher, new Model(null), new Title('Le brief'));
        $page->setContent(new Content("<p> </p>\n"));
        $this->pages[(string) $page->getId()] = $page;
        $task = new WorkFolderTaskEntity($this->folder, 'Le brief', Fixtures::document($this->workspace, $this->launcher, 'Le brief'), $this->launcher);
        $task->setMetadata(['process_kind' => 'document', 'process_document_id' => (string) $page->getId()]);
        $handler = new UpdateWorkFolderTaskRequestHandler(
            $this->createMock(Validator::class),
            (new InMemoryWorkFolderTaskRepository())->add($task),
            documents: $this->pages(),
        );
        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $this->workspace)
            ->withAttribute(UserEntity::class, $this->launcher)
            ->withAttribute('id', (string) $task->getId())
            ->withParsedBody(['status' => 'done']);

        try {
            $handler->handle($request);
            self::fail('A blank page must not be done');
        } catch (ValidationException) {
            self::assertNotSame(WorkFolderTaskStatus::DONE, $task->getStatus());
        }

        $page->setContent(new Content('Brief du client'));
        $handler->handle($request);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());
    }
}
