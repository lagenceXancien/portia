<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTokenSecretEntity;
use Shared\Domain\ValueObjects\Id;

interface MicrosoftTokenSecretRepositoryInterface
{
    public function add(MicrosoftTokenSecretEntity $secret): void;

    public function findForWorkspaceCredential(
        Id $workspaceId,
        DelegatedCredentialEntity $credential,
    ): ?MicrosoftTokenSecretEntity;
}
