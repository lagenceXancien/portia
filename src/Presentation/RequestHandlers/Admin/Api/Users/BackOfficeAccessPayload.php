<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Exceptions\HttpException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\ValueObjects\Status;

/**
 * What a user API payload asks for the back-office (custom admin roles,
 * lot 3): admin_role_id names the new role (null: none); without it,
 * role = 0 takes the back-office back and role = 1 keeps the current role.
 */
final class BackOfficeAccessPayload
{
    public function __construct(
        private AdminRoleRepositoryInterface $roles,
        private AdminRoleRefusal $refusal = new AdminRoleRefusal(),
    ) {
    }

    /** Whether a new account would open the back-office. */
    public function opensBackOffice(object $payload): bool
    {
        $role = property_exists($payload, 'admin_role_id') ? $payload->admin_role_id : null;
        $flag = property_exists($payload, 'role') ? (int) $payload->role : 0;

        return $role || $flag === 1;
    }

    /**
     * @return AdminRoleEntity|false|null false when the role does not change, null to take it back
     * @throws HttpException 422 on admin_role_id when the role does not exist
     */
    public function newRole(object $payload): AdminRoleEntity|false|null
    {
        if (property_exists($payload, 'admin_role_id')) {
            return $payload->admin_role_id ? $this->role((string) $payload->admin_role_id) : null;
        }
        if (property_exists($payload, 'role') && (int) $payload->role === 0) {
            return null;
        }

        return false;
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) Status is an enum: tryFrom() is its lookup */
    public function newStatus(object $payload): ?Status
    {
        return property_exists($payload, 'status') ? Status::tryFrom((int) $payload->status) : null;
    }

    /** @throws HttpException */
    private function role(string $identifier): AdminRoleEntity
    {
        try {
            return $this->roles->ofId(new Id($identifier));
        } catch (AdminRoleNotFoundException $missing) {
            throw $this->refusal->unknownRole($missing);
        }
    }
}
