<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Domain\Entities\SharePointBindingEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * What the tree association asks of SharePoint, for one workspace, one
 * library and one operator. Locally there is no SharePoint: the tests give
 * a fake.
 */
interface SharePointTreeGatewayInterface
{
    /** @return list<SharePointBindingEntity> The active bindings of the site in the workspace */
    public function existingBindings(): array;

    /**
     * Binds the folder to the SharePoint folder, without its subfolders:
     * each subfolder has its own folder in the workspace. Nothing is copied.
     */
    public function bind(WorkFolderEntity $folder, string $itemId, string $sharePointPath): SharePointBindingEntity;
}
