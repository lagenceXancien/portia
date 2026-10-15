<?php

declare(strict_types=1);

namespace Microsoft\Application\Onboarding;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final readonly class OnboardingPolicy
{
    private const AUTHENTICATION_MAX_AGE_SECONDS = 300;
    private const ENTRA_CLOCK_SKEW_SECONDS = 300;

    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    public function assertOperator(
        WorkspaceEntity $workspace,
        UserEntity $operator,
    ): void {
        if ($workspace->getOwner()->getId()->equals($operator->getId())) {
            return;
        }

        $membership = $this->memberships->findForWorkspaceAndUser(
            $workspace->getId(),
            $operator->getId(),
        );
        if (
            $membership === null || !$membership->isActive()
            || !$membership->getRole()->canManage()
        ) {
            throw new DomainException('Workspace manager permission is required.');
        }
    }

    public function assertCompletion(
        EnterpriseOnboardingDraftEntity $draft,
        MicrosoftAdminConsentEvidence $consent,
        MicrosoftOidcClaims $freshClaims,
    ): void {
        if (
            !$consent->tenantId->equals($draft->getExpectedTenantId())
            || !$freshClaims->tenantId->equals($draft->getExpectedTenantId())
        ) {
            throw new DomainException('Exact-tenant onboarding proof is required.');
        }
        if (!in_array('Avatawork.TenantAdmin', $freshClaims->roles, true)) {
            throw new DomainException('The Avatawork.TenantAdmin app role is required.');
        }
        // The authorize request already enforces prompt=login and max_age=300.
        // Entra may backdate token timestamps for its documented clock-skew window.
        if (
            $freshClaims->authenticatedAt === null
            || $freshClaims->authenticatedAt < (new DateTimeImmutable())->modify(sprintf(
                '-%d seconds',
                self::AUTHENTICATION_MAX_AGE_SECONDS + self::ENTRA_CLOCK_SKEW_SECONDS,
            ))
        ) {
            throw new DomainException('A recent Microsoft authentication is required.');
        }
    }
}
