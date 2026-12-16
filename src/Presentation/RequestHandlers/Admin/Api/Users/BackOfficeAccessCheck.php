<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Exceptions\HttpException;
use Shared\Domain\ValueObjects\Id;
use User\Application\Services\AdminRoleAudit;
use User\Application\Services\AdminRoleGuard;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;

/**
 * The guardrails of the admin roles around the user API (custom admin
 * roles, lot 3): before a PATCH changes an account's role or status, and
 * the admin.role_assigned event after it.
 */
final class BackOfficeAccessCheck
{
    public function __construct(
        private UserRepositoryInterface $users,
        private BackOfficeAccessPayload $payload,
        private AdminRoleGuard $guard,
        private AdminRoleAudit $audit,
        private AdminRoleRefusal $refusal = new AdminRoleRefusal(),
    ) {
    }

    /**
     * Checks the change the payload asks for; returns the account's current
     * role, for the event once the change is saved.
     *
     * @return array{0: UserEntity, 1: ?AdminRoleEntity}|null null when the account does not exist, or no actor
     * @throws HttpException
     */
    public function before(?UserEntity $actor, string $targetId, object $payload): ?array
    {
        if ($actor === null) {
            return null;
        }
        try {
            $target = $this->users->ofId(new Id($targetId));
        } catch (UserNotFoundException) {
            return null;
        }
        $current = $target->isAdmin() ? $target->getAdminRole() : null;

        try {
            $this->guard->assertAccountChange(
                $actor,
                $target,
                $this->payload->newRole($payload),
                $this->payload->newStatus($payload),
            );
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused, 'admin_role_id');
        }

        return [$target, $current];
    }

    /**
     * A new account that opens the back-office: giving it a role needs
     * admin.roles.manage, like any assignment.
     *
     * @throws HttpException
     */
    public function beforeCreation(?UserEntity $actor, object $payload): void
    {
        if (!$this->payload->opensBackOffice($payload)) {
            return;
        }
        try {
            $this->guard->assertMayGiveRole($actor);
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused, 'admin_role_id');
        }
    }

    /**
     * The last active super administrator is never deleted.
     *
     * @throws HttpException
     */
    public function beforeDeletion(UserEntity $target): void
    {
        try {
            $this->guard->assertDeletion($target);
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused);
        }
    }

    /** Writes admin.role_assigned when the role did change. */
    public function after(?UserEntity $actor, UserEntity $target, ?AdminRoleEntity $before): void
    {
        if ($actor === null) {
            return;
        }
        $after = $target->isAdmin() ? $target->getAdminRole() : null;
        if ($before?->getId()->getValue()->toString() !== $after?->getId()->getValue()->toString()) {
            $this->audit->roleAssigned($actor, $target, $before, $after);
        }
    }
}
