<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What every call of the screen names: the library, the workspace, the owner, and how deep to read. */
final class TreeRequest
{
    public function __construct(
        public readonly SharePointDriveSelectionEntity $drive,
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $operator,
        public readonly int $depth,
    ) {
    }
}
