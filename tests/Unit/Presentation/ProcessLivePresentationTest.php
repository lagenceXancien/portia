<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessRuns, ProcessSteps, ProcessTemplates, TaskNotices};
use Presentation\Validation\ValidationException;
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
 * Fix #4: a live presentation (in a meeting) finishes a « Present » step with its date and note,
 * and « Request approval » is visible outside « ... > Share ».
 */
final class ProcessLivePresentationTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $launcher;
    private UserEntity $presenter;
    private UserEntity $stranger;
    private WorkspaceEntity $workspace;
    private WorkFolderEntity $folder;
    /** @var array<string, WorkFolderTaskEntity> */
    private array $tasks = [];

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
        $this->presenter = new UserEntity(new Email('koffi@example.test'), new FirstName('Koffi'), new LastName('Mensah'));
        $this->stranger = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('User'));
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Prospect Test', $this->launcher);
        $this->tasks = [];
    }

    public function testLivePresentationInMeetingFinishesPresentStepWithDateAndNote(): void
    {
        $taskRepo = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $taskRepo->method('add')->willReturnCallback(function (WorkFolderTaskEntity $task) use ($taskRepo): WorkFolderTaskRepositoryInterface {
            $this->tasks[(string) $task->getId()] = $task;
            return $taskRepo;
        });
        $taskRepo->method('ofId')->willReturnCallback(fn ($id): WorkFolderTaskEntity => $this->tasks[(string) $id]);
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$this->launcher, $this->presenter]);
        $steps = new ProcessSteps(
            $taskRepo,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $assignees,
            $this->createMock(TaskNotices::class),
            $this->store,
            $this->createMock(EntityManagerInterface::class),
        );
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($this->folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturnCallback(fn ($id) => (string) $id === (string) $this->presenter->getId() ? $this->presenter : $this->launcher);
        $templates = new ProcessTemplates($this->store);
        $runs = new ProcessRuns($this->store, $templates, $steps, $folders, $this->createMock(WorkFolderService::class), $users, $taskRepo);

        $ws = (string) $this->workspace->getId();
        $launcherId = (string) $this->launcher->getId();
        $presenterId = (string) $this->presenter->getId();
        $process = $templates->save($ws, $launcherId, [
            'name' => 'Présentation client',
            'nodes' => [
                ['id' => 's', 'type' => 'start', 'label' => 'Début', 'config' => []],
                ['id' => 'p', 'type' => 'present', 'label' => 'Présenter la recommandation', 'config' => ['who' => ['type' => 'user', 'id' => $presenterId], 'due_days' => 0]],
                ['id' => 'e', 'type' => 'end', 'label' => 'Fin', 'config' => []],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'p', 'port' => 'next'],
                ['from' => 'p', 'to' => 'e', 'port' => 'next'],
            ],
        ]);

        $run = $runs->launch($process['id'], $this->folder, $this->launcher);
        $taskId = $run['payload']['steps']['p']['task_id'];
        $task = $this->tasks[$taskId];
        self::assertSame('present', $task->getMetadata()['process_kind']);

        // Someone not assigned and not the launcher is refused.
        try {
            $runs->presentedLive($run, 'p', $this->stranger, '2026-12-09', 'Note');
            self::fail('Stranger must not complete the presentation step.');
        } catch (ValidationException) {
        }

        // An invalid date is refused, so are none and one still to come (essai 17/12).
        foreach (['09/12/2026', '', date('Y-m-d', time() + 30 * 86400)] as $wrong) {
            try {
                $runs->presentedLive($run, 'p', $this->presenter, $wrong, 'Note');
                self::fail('Wrong date « ' . $wrong . ' » must be refused.');
            } catch (ValidationException) {
            }
        }

        // Marking presented in a meeting finishes the step and closes its task without any email review sent.
        $done = $runs->presentedLive($run, 'p', $this->presenter, '2026-12-09', 'Présentée en salle avec le DG, très bon accueil.');
        self::assertSame('done', $done['status']);
        self::assertSame('next', $done['payload']['steps']['p']['port']);
        self::assertSame('live', $done['payload']['steps']['p']['presented']['mode']);
        self::assertSame('2026-12-09', $done['payload']['steps']['p']['presented']['date']);
        self::assertSame('Présentée en salle avec le DG, très bon accueil.', $done['payload']['steps']['p']['presented']['note']);
        self::assertSame('Koffi Mensah', $done['payload']['steps']['p']['presented']['by']);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());
        self::assertSame('2026-12-09', $task->getMetadata()['process_presented']['date']);
    }

    public function testRequestApprovalIsVisibleOutsideMoreShareMenu(): void
    {
        $root = dirname(__DIR__, 3);
        $head = (string) file_get_contents($root . '/resources/views/snippets/head/client-presentation.twig');
        $modal = (string) file_get_contents($root . '/resources/views/templates/app/client-presentation.twig');

        self::assertStringContainsString('requestReview()', $head, 'Request approval must be visible directly in the presentation header bar.');
        self::assertStringContainsString('Request approval', $head);
        self::assertStringContainsString('requestReview()', $modal, 'Request approval must also be available in the Share modal.');
    }
}
