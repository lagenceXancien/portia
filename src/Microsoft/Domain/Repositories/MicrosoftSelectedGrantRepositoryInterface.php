<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Shared\Domain\ValueObjects\Id;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;

interface MicrosoftSelectedGrantRepositoryInterface
{
    public function add(MicrosoftSelectedGrantEntity $grant): void;

    public function findForWorkspaceAndId(Id $workspaceId, Id $grantId): ?MicrosoftSelectedGrantEntity;

    /** @return list<MicrosoftSelectedGrantEntity> */
    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array;

    public function findForWorkspaceConnectionSiteAndMode(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        string $siteId,
        GraphAccessMode $mode,
    ): ?MicrosoftSelectedGrantEntity;
}
