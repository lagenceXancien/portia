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
    public function findForWorkspaceSite(Id $workspaceId, SharePointSiteConnectionEntity $site): ?SharePointDriveSelectionEntity;
}
