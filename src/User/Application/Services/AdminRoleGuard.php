<?php

declare(strict_types=1);

namespace User\Application\Services;

use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Status;

/**
 * The guardrails on accounts (custom admin roles, lot 3), checked before an
 * account's role, status or existence changes:
 *
 * - giving or taking back a role needs admin.roles.manage;
 * - nobody changes their own role;
 * - there is always at least one active super administrator: the last one
 *   cannot lose the role, be deactivated or be deleted.
 */
class AdminRoleGuard
{
    public function __construct(private AdminRoleRepositoryInterface $roles)
    {
    }

    /**
     * @param AdminRoleEntity|false|null $newRole false when the role does not change, null to take it back
     * @param Status|null $newStatus null when the status does not change
     * @throws AdminRoleRefusedException
     */
    public function assertAccountChange(
        UserEntity $actor,
        UserEntity $target,
        AdminRoleEntity|false|null $newRole,
        ?Status $newStatus,
    ): void {
        $current = $target->isAdmin() ? $target->getAdminRole() : null;
        $roleChanges = $newRole !== false && !$this->same($current, $newRole);
        if ($roleChanges) {
            $this->assertMayAssign($actor, $target);
        }

        $losesSystemRole = $roleChanges && ($newRole === null || !$newRole->isSystem());
        $deactivated = $newStatus === Status::INACTIVE && $target->getStatus() === Status::ACTIVE;
        if ($losesSystemRole || $deactivated) {
            $this->assertNotLastSuperAdministrator($target);
        }
    }

    /**
     * Giving a role to a new account needs admin.roles.manage, like any
     * assignment; without a signed-in actor it is refused.
     *
     * @throws AdminRoleRefusedException
     */
    public function assertMayGiveRole(?UserEntity $actor): void
    {
        if ($actor === null || !$actor->canAdmin(AdminPermission::ROLES_MANAGE)) {
            throw new AdminRoleRefusedException('roles_manage_required');
        }
    }

    /** @throws AdminRoleRefusedException */
    private function assertMayAssign(UserEntity $actor, UserEntity $target): void
    {
        if (!$actor->canAdmin(AdminPermission::ROLES_MANAGE)) {
            throw new AdminRoleRefusedException('roles_manage_required');
        }
        if ($actor->getId()->equals($target->getId())) {
            throw new AdminRoleRefusedException('own_role');
        }
    }

    /** @throws AdminRoleRefusedException */
    public function assertDeletion(UserEntity $target): void
    {
        $this->assertNotLastSuperAdministrator($target);
    }

    /** @throws AdminRoleRefusedException */
    private function assertNotLastSuperAdministrator(UserEntity $target): void
    {
        $role = $target->isAdmin() ? $target->getAdminRole() : null;
        if ($role === null || !$role->isSystem() || $target->getStatus() !== Status::ACTIVE) {
            return;
        }
        if ($this->roles->countActiveAccounts($role) <= 1) {
            throw new AdminRoleRefusedException('last_super_admin');
        }
    }

    private function same(?AdminRoleEntity $current, ?AdminRoleEntity $next): bool
    {
        if ($current === null || $next === null) {
            return $current === $next;
        }

        return $current->getId()->equals($next->getId());
    }
}
