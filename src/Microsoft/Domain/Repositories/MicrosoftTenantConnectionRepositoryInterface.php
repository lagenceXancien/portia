<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

interface MicrosoftTenantConnectionRepositoryInterface
{
    public function add(MicrosoftTenantConnectionEntity $connection): void;
    public function findForWorkspaceAndTenant(Id $workspaceId, MicrosoftTenantId $tenantId): ?MicrosoftTenantConnectionEntity;
    public function findForWorkspaceAndId(Id $workspaceId, Id $connectionId): ?MicrosoftTenantConnectionEntity;

    /** @return list<MicrosoftTenantConnectionEntity> */
    public function listForWorkspace(Id $workspaceId): array;
    /** @return list<MicrosoftTenantConnectionEntity> */
    public function listActive(int $limit = 20): array;
    /** @return list<MicrosoftTenantConnectionEntity> */
    public function listActiveAfter(?Id $afterId, int $limit = 20): array;
}
