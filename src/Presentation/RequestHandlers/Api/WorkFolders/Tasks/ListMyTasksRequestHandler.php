<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « My tasks » (trou n°8): the tasks of this workspace in every folder I can still see.
 *
 *   ?view=todo     (default) the open tasks I must do, the earliest due date first, those without one last;
 *   ?view=waiting  the open tasks I gave someone else (09/11), the same order;
 *   ?view=done     the tasks I did, the latest first.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
#[Route(path: '/mine', method: RequestMethod::GET)]
class ListMyTasksRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    // ponytail: one page of 200 tasks, no paging; add the cursor when someone owns more.
    private const LIMIT = 200;

    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private TaskAssignee $assignees,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $view = (string) ($request->getQueryParams()['view'] ?? 'todo');

        $tasks = $this->tasks->filterByWorkspace($workspace);
        $tasks = match ($view) {
            'waiting' => $tasks->filterByCreator($user->getId())->open(),
            'done' => $tasks->filterByAssignee($user->getId())->filterByStatus(WorkFolderTaskStatus::DONE),
            default => $tasks->filterByAssignee($user->getId())->open(),
        };

        $mine = [];
        foreach ($tasks->setMaxResults(new MaxResults(self::LIMIT)) as $task) {
            $folder = $task->getFolder();
            $someoneElse = $task->getAssignee() !== null && !$task->getAssignee()->getId()->equals($user->getId());
            if ($folder->isTrashed() || ($view === 'waiting' && !$someoneElse)) {
                continue;
            }
            // Only the folders I can still see, whatever the view.
            if ($this->assignees->canBeAssigned($user, $folder)) {
                $mine[] = $task;
            }
        }

        usort($mine, $view === 'done'
            ? static fn (WorkFolderTaskEntity $left, WorkFolderTaskEntity $right): int
                => ($right->getCompletedAt()?->getTimestamp() ?? 0) <=> ($left->getCompletedAt()?->getTimestamp() ?? 0)
            : static fn (WorkFolderTaskEntity $left, WorkFolderTaskEntity $right): int
                => self::dueOrder($left) <=> self::dueOrder($right));

        $res = new ListResource();
        foreach ($mine as $task) {
            $res->pushData(new WorkFolderTaskResource($task, $user));
        }

        return new JsonResponse($res);
    }

    /** The earliest due date first, those without one last, then the folder's own order. */
    private static function dueOrder(WorkFolderTaskEntity $task): array
    {
        return [$task->getDueAt() === null, $task->getDueAt()?->getTimestamp(), $task->getSortOrder()];
    }
}
