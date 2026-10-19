<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointSiteConnectionRepositoryInterface
{
    public function add(SharePointSiteConnectionEntity $site): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointSiteConnectionEntity;
    public function findForWorkspaceConnectionAndSite(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, string $siteId): ?SharePointSiteConnectionEntity;
    /** @return list<SharePointSiteConnectionEntity> */
    public function listForWorkspaceConnection(Id $workspaceId, MicrosoftTenantConnectionEntity $connection): array;
}
