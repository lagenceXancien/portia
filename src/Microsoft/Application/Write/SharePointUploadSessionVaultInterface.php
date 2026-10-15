<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DateTimeImmutable;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointUploadSessionVaultInterface
{
    public function store(
        SharePointWriteOperationEntity $operation,
        string $uploadUrl,
        DateTimeImmutable $expiresAt,
    ): void;

    public function retrieveForUse(
        Id $workspaceId,
        SharePointWriteOperationEntity $operation,
    ): SensitiveTokenLease;

    public function destroy(Id $workspaceId, SharePointWriteOperationEntity $operation): void;
}
