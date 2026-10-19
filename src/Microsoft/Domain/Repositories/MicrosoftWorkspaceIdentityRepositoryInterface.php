<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

interface MicrosoftWorkspaceIdentityRepositoryInterface
{
    public function add(MicrosoftWorkspaceIdentityEntity $identity): void;
    public function findForWorkspaceConnectionAndObject(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftObjectId $objectId,
    ): ?MicrosoftWorkspaceIdentityEntity;
    public function findForWorkspaceAndId(Id $workspaceId, Id $identityId): ?MicrosoftWorkspaceIdentityEntity;

    public function findForWorkspaceConnectionAndUser(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        UserEntity $user,
    ): ?MicrosoftWorkspaceIdentityEntity;

    /** @return list<MicrosoftWorkspaceIdentityEntity> */
    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array;
}
