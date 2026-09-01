<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderAccessControl
{
    public function isGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity $workspace
    ): bool {
        return match ($permission) {
            Permission::WORK_FOLDER_READ,
            Permission::WORK_FOLDER_EDIT => $this->canRead($user, $workspace),
            Permission::WORK_FOLDER_DELETE => $this->canManage($user, $workspace),
            default => false,
        };
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        WorkspaceEntity $workspace
    ): void {
        if (!$this->isGranted($permission, $user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canRead(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $workspace->hasUser($user);
    }

    private function canManage(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $workspace->getOwner()->getId()->equals($user->getId());
    }
}
