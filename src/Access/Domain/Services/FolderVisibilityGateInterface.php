<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A second word on folder visibility, beside the workspace's sharing (AX
 * Brain and SharePoint, lot 4): a folder bound to SharePoint is seen only
 * by those who can open it there. The Microsoft module gives the answer;
 * without it, every folder passes.
 */
interface FolderVisibilityGateInterface
{
    /** Whether this person may see the folder, given the folder and every folder above it. */
    public function allows(UserEntity $user, WorkFolderEntity $folder): bool;

    /**
     * The folders of the workspace this person may not see; their
     * descendants follow through the closure table.
     *
     * @return list<Id>
     */
    public function hiddenFolderIds(UserEntity $user, WorkspaceEntity $workspace): array;
}
