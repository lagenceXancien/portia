<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\StatusCode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait AuthorizesWorkFolderAccess
{
    protected function denyUnlessWorkFolderGranted(
        Permission $permission,
        ServerRequestInterface $request,
        ?WorkspaceEntity $workspace = null
    ): void {
        /** @var UserEntity|null $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $workspace ??= $request->getAttribute(WorkspaceEntity::class);

        if (!$workspace instanceof WorkspaceEntity) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        (new WorkFolderAccessControl())->denyUnlessGranted($permission, $user, $workspace);
    }
}
