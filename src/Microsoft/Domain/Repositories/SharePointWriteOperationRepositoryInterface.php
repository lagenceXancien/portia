<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointWriteOperationRepositoryInterface
{
    public function add(SharePointWriteOperationEntity $operation): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointWriteOperationEntity;
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?SharePointWriteOperationEntity;
    public function countActiveForWorkspace(Id $workspaceId): int;
    public function countActiveForTenant(string $tenantId): int;
    /** @return list<SharePointWriteOperationEntity> */
    public function listActiveForWorkspaceSite(Id $workspaceId, Id $siteId, int $limit = 100): array;
}
