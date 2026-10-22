<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Microsoft groups give workspace roles (trou n°4, 22/10). At each Microsoft
 * sign-in a member gets the highest role bound to one of their groups; in no
 * bound group, they stay an editor. Only workspaces whose owner bound at least
 * one group are concerned; the others keep their manual roles.
 */
final class MicrosoftGroupRoles
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MicrosoftDirectory $directory,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** Never blocks a sign-in: Microsoft unavailable leaves the roles as they were. */
    public function atSignIn(UserEntity $user, string $tenantId, string $objectId): void
    {
        foreach ($this->directory->boundConnections($tenantId) as [$connection, $bound]) {
            $workspace = $connection->getWorkspace();
            if (!$workspace->hasUser($user) || $workspace->getOwner()->getId()->equals($user->getId())) {
                continue;
            }
            try {
                $this->apply($connection, $user, $this->directory->roleOf($connection, $bound, $objectId));
            } catch (Throwable $error) {
                $this->logger?->warning('microsoft_group_roles_unavailable', ['error_class' => $error::class]);
            }
        }
        $this->entityManager->flush();
    }

    private function apply(
        MicrosoftTenantConnectionEntity $connection,
        UserEntity $user,
        ?WorkspaceMembershipRole $role,
    ): void {
        $workspace = $connection->getWorkspace();
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $user->getId());
        if ($role === null) {
            // In no bound group: the default editor role, not a removal (Yves, 22/10).
            if ($membership?->getOrigin() === WorkspaceMembershipOrigin::MICROSOFT) {
                $membership->synchronizeRole(WorkspaceMembershipRole::EDITOR);
            }

            return;
        }
        if ($membership === null) {
            $this->memberships->add(new WorkspaceMembershipEntity(
                $workspace,
                $user,
                $role,
                WorkspaceMembershipOrigin::MICROSOFT,
                $connection,
            ));

            return;
        }
        $membership->followMicrosoft($connection, $role);
    }
}
