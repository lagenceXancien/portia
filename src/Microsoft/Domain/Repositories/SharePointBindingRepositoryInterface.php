<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use DateTimeImmutable;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

interface SharePointBindingRepositoryInterface
{
    public function add(SharePointBindingEntity $binding): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointBindingEntity;
    public function findForWorkspaceWorkFolder(Id $workspaceId, WorkFolderEntity $folder): ?SharePointBindingEntity;
    /** @return list<SharePointBindingEntity> */
    public function listForWorkspaceSite(Id $workspaceId, Id $siteId): array;

    /**
     * The active bindings of a workspace, for the folders SharePoint's rights hide (lot 4).
     *
     * @return list<SharePointBindingEntity>
     */
    public function listActiveForWorkspace(Id $workspaceId): array;

    /**
     * The active bindings of every workspace, the most used first (lot 4 warm-up).
     *
     * @return list<SharePointBindingEntity>
     */
    public function listActive(int $limit): array;

    /**
     * The active bindings SharePoint has not been asked about for a while,
     * the longest-waiting first (AX Brain and SharePoint, lot 7).
     *
     * @return list<SharePointBindingEntity>
     */
    public function listToFollow(DateTimeImmutable $notFollowedSince, int $limit): array;

    /** The active binding of a SharePoint folder in a library, when a folder of the workspace is bound to it. */
    public function findActiveForDriveItem(
        SharePointDriveSelectionEntity $drive,
        string $itemId,
    ): ?SharePointBindingEntity;
}
