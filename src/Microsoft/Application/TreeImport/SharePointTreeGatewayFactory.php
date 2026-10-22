<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Opens a Graph gateway on the library a tree names, connected in the workspace. */
final class SharePointTreeGatewayFactory implements SharePointTreeGatewayFactoryInterface
{
    public function __construct(
        private SharePointWorkspaceConnectionLocator $locator,
        private SharePointBrowserInterface $browser,
        private SharePointTreeServices $services,
    ) {
    }

    public function open(
        TreeDefinition $tree,
        WorkspaceEntity $workspace,
        UserEntity $operator,
    ): SharePointTreeGatewayInterface {
        $target = $this->locator->locate($tree, $workspace, $operator);

        return new GraphSharePointTreeGateway(
            $target,
            $operator,
            new SharePointPathResolver($this->browser, $target->drive, $target->context),
            $this->services,
        );
    }
}
