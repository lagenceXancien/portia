<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointSourceScopeRepositoryInterface
{
    public function add(SharePointSourceScopeEntity $source): void;
    public function remove(SharePointSourceScopeEntity $source): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $sourceId): ?SharePointSourceScopeEntity;
    public function findForBinding(Id $workspaceId, SharePointBindingEntity $binding): ?SharePointSourceScopeEntity;
    /** @return list<SharePointSourceScopeEntity> */
    public function listForWorkspace(Id $workspaceId): array;
    /** @return list<SharePointSourceScopeEntity> */
    public function listNeedingSync(int $limit = 10): array;
}
