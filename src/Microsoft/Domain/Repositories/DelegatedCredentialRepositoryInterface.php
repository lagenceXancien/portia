<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Shared\Domain\ValueObjects\Id;

interface DelegatedCredentialRepositoryInterface
{
    public function add(DelegatedCredentialEntity $credential): void;

    public function findForWorkspaceAndId(Id $workspaceId, Id $credentialId): ?DelegatedCredentialEntity;

    public function findForWorkspaceIdentityAndApplication(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftWorkspaceIdentityEntity $identity,
        MicrosoftClientId $clientId,
    ): ?DelegatedCredentialEntity;

    /** @return list<DelegatedCredentialEntity> */
    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array;
}
