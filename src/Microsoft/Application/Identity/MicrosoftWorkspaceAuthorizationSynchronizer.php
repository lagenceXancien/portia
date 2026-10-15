<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

final class MicrosoftWorkspaceAuthorizationSynchronizer
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    /** @param iterable<MicrosoftGroupRoleBindingEntity> $bindings */
    public function synchronize(
        MicrosoftWorkspaceIdentityEntity $identity,
        MicrosoftOidcClaims $claims,
        iterable $bindings,
    ): ?WorkspaceMembershipEntity {
        $connection = $identity->getTenantConnection();
        $workspace = $identity->getWorkspace();
        $membership = $this->memberships->findMicrosoftMembership(
            $workspace,
            $identity->getUser(),
            $connection,
        );

        $effectiveRole = $this->effectiveRoleFor($claims, $bindings, $workspace);
        if ($effectiveRole === null) {
            $membership?->revoke();
            if ($workspace->hasUser($identity->getUser())) {
                $workspace->removeUser($identity->getUser());
            }
            $this->record($identity, 'revoked', null);
            return null;
        }

        if ($membership === null) {
            $membership = new WorkspaceMembershipEntity(
                $workspace,
                $identity->getUser(),
                $effectiveRole,
                WorkspaceMembershipOrigin::MICROSOFT,
                $connection,
            );
            $this->memberships->add($membership);
            $this->em->persist($membership);
            if (!$workspace->hasUser($identity->getUser())) {
                $workspace->addUser($identity->getUser());
            }
        } else {
            $membership->synchronizeRole($effectiveRole);
        }

        // A Microsoft sign-in is always scoped to this exact workspace. The
        // membership may already exist after a prior admission, so keeping
        // this assignment inside the creation branch can leave a returning
        // user in an unrelated (or empty) workspace.
        $identity->getUser()->setCurrentWorkspace($workspace);

        $this->record($identity, 'synchronized', $effectiveRole);

        return $membership;
    }

    /** @param iterable<MicrosoftGroupRoleBindingEntity> $bindings */
    public function effectiveRoleFor(
        MicrosoftOidcClaims $claims,
        iterable $bindings,
        \Workspace\Domain\Entities\WorkspaceEntity $workspace,
    ): ?WorkspaceMembershipRole {
        return $this->effectiveRole(
            $claims,
            $bindings,
            $workspace->getId()->getValue()->toString(),
        );
    }

    /**
     * @param iterable<MicrosoftGroupRoleBindingEntity> $bindings
     */
    private function effectiveRole(
        MicrosoftOidcClaims $claims,
        iterable $bindings,
        string $workspaceId,
    ): ?WorkspaceMembershipRole {
        $groupIds = array_map(static fn($id): string => $id->value, $claims->groups);
        $role = in_array('Avatawork.TenantAdmin', $claims->roles, true)
            ? WorkspaceMembershipRole::MANAGER
            : null;

        foreach ($bindings as $binding) {
            if ($binding->getWorkspace()->getId()->getValue()->toString() !== $workspaceId) {
                continue;
            }
            if (!in_array($binding->getGroupObjectId()->value, $groupIds, true)) {
                continue;
            }
            $role = $this->maximumRole($role, $binding->getRole());
        }

        return $role;
    }

    private function maximumRole(
        ?WorkspaceMembershipRole $left,
        WorkspaceMembershipRole $right,
    ): WorkspaceMembershipRole {
        $rank = [
            WorkspaceMembershipRole::VIEWER->value => 1,
            WorkspaceMembershipRole::EDITOR->value => 2,
            WorkspaceMembershipRole::MANAGER->value => 3,
        ];
        return $left === null || $rank[$right->value] > $rank[$left->value] ? $right : $left;
    }

    private function record(
        MicrosoftWorkspaceIdentityEntity $identity,
        string $outcome,
        ?WorkspaceMembershipRole $role,
    ): void {
        $this->audit?->recordBestEffort(
            'microsoft.role_sync',
            $outcome,
            'microsoft_identity',
            (string) $identity->getId(),
            'workspace_membership',
            (string) $identity->getUser()->getId(),
            (string) $identity->getWorkspace()->getId(),
            ['role' => $role?->value],
        );
    }
}
