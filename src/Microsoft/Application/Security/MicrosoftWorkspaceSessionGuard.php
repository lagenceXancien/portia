<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class MicrosoftWorkspaceSessionGuard
{
    public function __construct(
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private WorkspaceRepositoryInterface $workspaces,
    ) {
    }

    public function assertValid(UserEntity $user, MicrosoftWorkspaceSessionContext $context): void
    {
        $workspace = $this->workspaces->ofId($context->workspaceId);
        $identity = $this->identities->findForWorkspaceAndId($context->workspaceId, $context->identityId);
        $connection = $this->connections->findForWorkspaceAndId($context->workspaceId, $context->connectionId);
        $membership = $this->memberships->findForWorkspaceAndUser($context->workspaceId, $user->getId());

        if (
            $identity === null
            || $connection === null
            || $membership === null
            || !$identity->getUser()->getId()->equals($user->getId())
            || !$identity->isActive()
            || !$identity->getTenantConnection()->getId()->equals($connection->getId())
            || $membership->getTenantConnection() === null
            || !$membership->getTenantConnection()->getId()->equals($connection->getId())
            || !$connection->isActive()
            || !$membership->isActive()
            || $identity->getAuthzVersion() !== $context->identityAuthzVersion
            || $membership->getAuthzVersion() !== $context->membershipAuthzVersion
            || $connection->getAuthzVersion() !== $context->connectionAuthzVersion
            || $workspace->getAuthzVersion() !== $context->workspaceAuthzVersion
        ) {
            throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::CONNECTION_SUSPENDED);
        }
    }
}
