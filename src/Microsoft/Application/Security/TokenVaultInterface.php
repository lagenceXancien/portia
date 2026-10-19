<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use DateTimeImmutable;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Shared\Domain\ValueObjects\Id;

interface TokenVaultInterface
{
    public function store(DelegatedCredentialEntity $credential, string $refreshToken): void;

    public function retrieveForUse(Id $workspaceId, DelegatedCredentialEntity $credential): SensitiveTokenLease;

    public function rotate(
        Id $workspaceId,
        DelegatedCredentialEntity $credential,
        string $newRefreshToken,
        ?DateTimeImmutable $expiresAt = null,
    ): void;

    public function revoke(Id $workspaceId, DelegatedCredentialEntity $credential): void;

    public function destroy(Id $workspaceId, DelegatedCredentialEntity $credential): void;
}
