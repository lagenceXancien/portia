<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointWriteConfirmationEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointWriteConfirmationRepositoryInterface
{
    public function add(SharePointWriteConfirmationEntity $confirmation): void;
    public function lockForWorkspaceAndTokenHash(Id $workspaceId, string $tokenHash): ?SharePointWriteConfirmationEntity;
}
