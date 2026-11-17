<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Services\FolderStatuses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The statuses of the folders (17/11), in their order: for whoever reads folders; managed by the workspace's managers. */
#[Route(path: '/work-folders/statuses', method: RequestMethod::GET)]
final class ListFolderStatusesRequestHandler extends Api implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private FolderStatuses $statuses,
        private WorkspaceAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse([
            'statuses' => $this->statuses->all((string) $workspace->getId()),
            'can_manage' => $this->access->canManageWorkspace($user, $workspace),
        ]);
    }
}
