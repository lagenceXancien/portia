<?php

declare(strict_types=1);

namespace Workspace\Application;

use AgentWork\Domain\MissionException;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipOrigin;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A member's role in the workspace (trou n°5). Without a recorded role a
 * member is an editor. The owner changes it; a role that comes from a
 * Microsoft group is changed in Microsoft.
 */
final class WorkspaceRoles
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array{role:string,from_microsoft:bool} */
    public function roleOf(WorkspaceEntity $workspace, UserEntity $member): array
    {
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $member->getId());

        return [
            'role' => ($membership?->getRole() ?? WorkspaceMembershipRole::EDITOR)->value,
            'from_microsoft' => $membership?->getOrigin() === WorkspaceMembershipOrigin::MICROSOFT,
        ];
    }

    public function set(WorkspaceEntity $workspace, UserEntity $owner, string $userId, string $role): void
    {
        if (!$workspace->getOwner()->getId()->equals($owner->getId())) {
            throw new MissionException('workspace_owner_required', 403);
        }
        $value = match ($role) {
            'viewer' => WorkspaceMembershipRole::VIEWER,
            'editor' => WorkspaceMembershipRole::EDITOR,
            'manager' => WorkspaceMembershipRole::MANAGER,
            default => null,
        };
        $member = null;
        foreach ($workspace->getUsers() as $user) {
            if ((string) $user->getId() === $userId) {
                $member = $user;
            }
        }
        if ($value === null || $member === null) {
            throw new MissionException('invalid_role', 422);
        }
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $member->getId());
        if ($membership?->getOrigin() === WorkspaceMembershipOrigin::MICROSOFT) {
            throw new MissionException('role_managed_by_microsoft', 409);
        }
        if ($membership === null) {
            $this->memberships->add(new WorkspaceMembershipEntity($workspace, $member, $value));
        }
        $membership?->synchronizeRole($value);
        $this->entityManager->flush();
    }
}
