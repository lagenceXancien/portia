<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Router\Attributes\Path;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path('/work-folder-tasks')]
abstract class WorkFolderTaskObjectsApi extends Api
{
    use AuthorizesWorkFolderAccess;

    protected function findTask(
        ServerRequestInterface $request,
        WorkFolderTaskRepositoryInterface $tasks,
        Permission $permission = Permission::WORK_FOLDER_READ
    ): WorkFolderTaskEntity {
        try {
            $task = $tasks->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderTaskNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$task->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $this->denyUnlessWorkFolderGranted($permission, $request, $workspace);

        return $task;
    }
}
