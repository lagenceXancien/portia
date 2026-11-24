<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use DateTimeImmutable;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\ListMyTasksRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** « My tasks », lot 2 of the redesign (09/11): to do, waiting on others, done; the personal folder renamed. */
class MyTasksViewsTest extends TestCase
{
    public function testTheThreeViewsOfMyTasks(): void
    {
        [$me, $workspace] = Fixtures::userAndWorkspace();
        [$colleague] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Café Aurore', $me);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Lancement', $me))->setParent($client);

        $tasks = new InMemoryWorkFolderTaskRepository();
        $later = $this->task($folder, 'Réserver le studio', $me, $me, new DateTimeImmutable('+5 days'));
        $sooner = $this->task($folder, 'Appeler le client', $me, $me, new DateTimeImmutable('+1 day'));
        $undated = $this->task($folder, 'Classer les photos', $me, $me, null);
        $given = $this->task($folder, 'Monter le film', $me, $colleague, null);
        $done = $this->task($folder, 'Envoyer le devis', $me, $me, null)->setStatus(WorkFolderTaskStatus::DONE);
        foreach ([$later, $sooner, $undated, $given, $done] as $task) {
            $tasks->add($task);
        }

        self::assertSame(['Appeler le client', 'Réserver le studio', 'Classer les photos'], $this->titles($tasks, $workspace, $me, null));
        self::assertSame(['Monter le film'], $this->titles($tasks, $workspace, $me, 'waiting'));
        self::assertSame(['Envoyer le devis'], $this->titles($tasks, $workspace, $me, 'done'));

        $body = $this->list($tasks, $workspace, $me, null);
        self::assertSame('Café Aurore', $body['data'][0]['folder_parent_name']);
    }

    public function testThePersonalFolderTakesItsNewNameAndKeepsItsTasks(): void
    {
        [$me, $workspace] = Fixtures::userAndWorkspace();
        $folders = new InMemoryWorkFolderRepository();
        $old = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Mes tâches', $me);
        $folders->add($old);
        $service = new WorkFolderService($folders);

        $found = $service->ownProject($workspace, $me, 'Personnel', ['Mes tâches']);

        self::assertSame($old, $found);
        self::assertSame('Personnel', $found->getName());
        self::assertSame($old, $service->ownProject($workspace, $me, 'Personnel', ['Mes tâches']));
    }

    private function task(WorkFolderEntity $folder, string $title, UserEntity $by, UserEntity $for, ?DateTimeImmutable $due): WorkFolderTaskEntity
    {
        $task = new WorkFolderTaskEntity($folder, $title, Fixtures::document($folder->getWorkspace(), $by, $title), $by);
        $task->setAssignee($for);
        $task->setDueAt($due);

        return $task;
    }

    private function list(InMemoryWorkFolderTaskRepository $tasks, WorkspaceEntity $workspace, UserEntity $me, ?string $view): array
    {
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('canBeAssigned')->willReturn(true);
        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $me)
            ->withQueryParams($view === null ? [] : ['view' => $view]);

        return json_decode((string) (new ListMyTasksRequestHandler($tasks, $assignees))->handle($request)->getBody(), true);
    }

    /** @return list<string> */
    private function titles(InMemoryWorkFolderTaskRepository $tasks, WorkspaceEntity $workspace, UserEntity $me, ?string $view): array
    {
        return array_column($this->list($tasks, $workspace, $me, $view)['data'], 'title');
    }
}
