<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Security;

use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;

final class WatchAccessPolicy
{
    public function __construct(private WorkFolderAccessControl $folders)
    {
    }

    public function canRead(UserEntity $user, WatchEntity $watch): bool
    {
        return $this->folders->isGranted(Permission::WORK_FOLDER_READ, $user, $watch->getFolder());
    }

    public function canEdit(UserEntity $user, WatchEntity $watch): bool
    {
        return $this->folders->isGranted(Permission::WORK_FOLDER_EDIT, $user, $watch->getFolder());
    }

    public function canDelete(UserEntity $user, WatchEntity $watch): bool
    {
        return $this->folders->isGranted(Permission::WORK_FOLDER_DELETE, $user, $watch->getFolder());
    }
}
