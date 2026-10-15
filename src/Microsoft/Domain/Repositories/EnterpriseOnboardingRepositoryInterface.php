<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

interface EnterpriseOnboardingRepositoryInterface
{
    public function add(EnterpriseOnboardingDraftEntity $draft): void;

    public function findForWorkspaceAndId(
        Id $workspaceId,
        Id $draftId,
    ): ?EnterpriseOnboardingDraftEntity;

    public function findForWorkspaceAndTenant(
        Id $workspaceId,
        MicrosoftTenantId $tenantId,
    ): ?EnterpriseOnboardingDraftEntity;
}
