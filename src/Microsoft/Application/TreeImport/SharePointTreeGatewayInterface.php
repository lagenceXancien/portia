<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use RuntimeException;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * What the tree import asks of SharePoint, for one workspace, one library
 * and one operator. Locally there is no SharePoint: the tests give a fake.
 */
interface SharePointTreeGatewayInterface
{
    /** Where the library is, for the report. */
    public function describe(): string;

    /**
     * The identifier of the folder at this path in the library.
     *
     * @throws RuntimeException when the path does not lead to a folder
     */
    public function folderItemId(string $sharePointPath): string;

    /** @return list<SharePointBindingEntity> The active bindings of the site in the workspace */
    public function existingBindings(): array;

    /**
     * Binds the folder to the SharePoint folder, without its subfolders:
     * each subfolder has its own Portia folder.
     */
    public function bind(WorkFolderEntity $folder, string $itemId, string $sharePointPath): SharePointBindingEntity;

    /** The source of the binding, created when there is none; its first sync is run. */
    public function synchronize(SharePointBindingEntity $binding, string $name): SharePointSourceScopeEntity;
}
