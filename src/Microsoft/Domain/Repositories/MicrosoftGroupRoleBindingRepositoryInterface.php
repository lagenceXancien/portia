<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Shared\Domain\ValueObjects\Id;

interface MicrosoftGroupRoleBindingRepositoryInterface
{
    public function add(MicrosoftGroupRoleBindingEntity $binding): void;

    /** @return iterable<MicrosoftGroupRoleBindingEntity> */
    public function forWorkspaceConnection(Id $workspaceId, MicrosoftTenantConnectionEntity $connection): iterable;

    public function findForWorkspaceConnectionAndGroup(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        \Microsoft\Domain\ValueObjects\MicrosoftObjectId $groupId,
    ): ?MicrosoftGroupRoleBindingEntity;

    public function remove(MicrosoftGroupRoleBindingEntity $binding): void;
}
