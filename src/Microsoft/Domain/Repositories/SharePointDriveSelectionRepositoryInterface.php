<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointDriveSelectionRepositoryInterface
{
    public function add(SharePointDriveSelectionEntity $drive): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointDriveSelectionEntity;
    /**
     * The libraries followed on a site, by name (AX Brain and SharePoint, lot 2).
     *
     * @return list<SharePointDriveSelectionEntity>
     */
    public function listForWorkspaceSite(Id $workspaceId, SharePointSiteConnectionEntity $site): array;

    public function findForWorkspaceSiteAndDrive(
        Id $workspaceId,
        SharePointSiteConnectionEntity $site,
        string $driveId,
    ): ?SharePointDriveSelectionEntity;

    public function remove(SharePointDriveSelectionEntity $drive): void;
}
