<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Opens the gateway to the library of a tree for an operator of the workspace. */
interface SharePointTreeGatewayFactoryInterface
{
    /**
     * @throws RuntimeException when the site or the library is not connected in the workspace,
     *                          or when the operator has no linked Microsoft account there
     */
    public function open(
        TreeDefinition $tree,
        WorkspaceEntity $workspace,
        UserEntity $operator,
    ): SharePointTreeGatewayInterface;
}
