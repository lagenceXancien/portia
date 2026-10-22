<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Everything a run needs, checked before anything is written: the tree, where it goes, who does it, through which library. */
final class TreeImportContext
{
    public function __construct(
        public readonly TreeDefinition $tree,
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $operator,
        public readonly SharePointTreeGatewayInterface $gateway,
    ) {
    }
}
