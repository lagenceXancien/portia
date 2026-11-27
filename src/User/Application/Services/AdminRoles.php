<?php

declare(strict_types=1);

namespace User\Application\Services;

use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;

/**
 * The roles screen (custom admin roles, lot 3): create, edit, duplicate and
 * delete a role, each change written to the security log. The system role
 * is never changed; a role still held by accounts is never deleted.
 */
class AdminRoles
{
    public function __construct(
        private AdminRoleRepositoryInterface $roles,
        private AdminRoleAudit $audit,
    ) {
    }

    /**
     * @param list<string> $keys
     * @throws AdminRoleRefusedException
     */
    public function create(UserEntity $actor, string $name, ?string $description, array $keys): AdminRoleEntity
    {
        $this->assertNameFree($name, null);
        $role = new AdminRoleEntity($name, $description, $this->permissions($keys));
        $this->roles->add($role);
        $this->roles->flush();
        $this->audit->roleChanged($actor, $role, 'create', $role->getPermissions(), []);

        return $role;
    }

    /**
     * Only what is given changes: a null name, description or key list
     * keeps the current one.
     *
     * @param list<string>|null $keys
     * @throws AdminRoleRefusedException
     * @throws AdminRoleNotFoundException
     */
    public function update(
        UserEntity $actor,
        Id $identifier,
        ?string $name,
        ?string $description,
        ?array $keys,
    ): AdminRoleEntity {
        $role = $this->editable($identifier);
        $before = $role->getPermissions();
        if ($name !== null) {
            $this->assertNameFree($name, $role);
            $role->rename($name);
        }
        if ($description !== null) {
            $role->describe($description);
        }
        if ($keys !== null) {
            $role->setPermissions($this->permissions($keys));
        }
        $this->roles->flush();
        $after = $role->getPermissions();
        $this->audit->roleChanged(
            $actor,
            $role,
            'update',
            array_values(array_diff($after, $before)),
            array_values(array_diff($before, $after)),
        );

        return $role;
    }

    /**
     * @throws AdminRoleRefusedException
     * @throws AdminRoleNotFoundException
     */
    public function delete(UserEntity $actor, Id $identifier): void
    {
        $role = $this->editable($identifier);
        $accounts = $this->roles->countAccounts($role);
        if ($accounts > 0) {
            throw new AdminRoleRefusedException('role_in_use', ['accounts' => $accounts]);
        }
        $removed = $role->getPermissions();
        $this->roles->remove($role);
        $this->roles->flush();
        $this->audit->roleChanged($actor, $role, 'delete', [], $removed);
    }

    /**
     * A copy named « <name> (copie) », numbered when the name is taken. The
     * copy of the system role holds every right of today, as an ordinary role.
     *
     * @throws AdminRoleNotFoundException
     */
    public function duplicate(UserEntity $actor, Id $identifier): AdminRoleEntity
    {
        $source = $this->roles->ofId($identifier);
        $keys = $source->isSystem() ? $this->allKeys() : $source->getPermissions();
        $copy = new AdminRoleEntity(
            $this->copyName($source->getName()),
            $source->getDescription(),
            $this->permissions($keys),
        );
        $this->roles->add($copy);
        $this->roles->flush();
        $this->audit->roleChanged($actor, $copy, 'duplicate', $copy->getPermissions(), []);

        return $copy;
    }

    /** @throws AdminRoleRefusedException|AdminRoleNotFoundException */
    private function editable(Id $identifier): AdminRoleEntity
    {
        $role = $this->roles->ofId($identifier);
        if ($role->isSystem()) {
            throw new AdminRoleRefusedException('system_role');
        }

        return $role;
    }

    /** @throws AdminRoleRefusedException */
    private function assertNameFree(string $name, ?AdminRoleEntity $self): void
    {
        try {
            $other = $this->roles->ofName(trim($name));
        } catch (AdminRoleNotFoundException) {
            return;
        }
        if ($self === null || !$other->getId()->equals($self->getId())) {
            throw new AdminRoleRefusedException('name_taken');
        }
    }

    private function copyName(string $name): string
    {
        $base = mb_substr($name, 0, AdminRoleEntity::NAME_MAX_LENGTH - 12) . ' (copie)';
        $candidate = $base;
        for ($number = 2; $this->nameTaken($candidate); $number++) {
            $candidate = $base . ' ' . $number;
        }

        return $candidate;
    }

    private function nameTaken(string $name): bool
    {
        try {
            $this->roles->ofName($name);
        } catch (AdminRoleNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * The rights named by the screen; an unknown key refuses the whole list.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) the catalogue is an enum: tryFrom() is its lookup
     * @param list<string> $keys
     * @return list<AdminPermission>
     * @throws AdminRoleRefusedException
     */
    private function permissions(array $keys): array
    {
        $permissions = [];
        foreach ($keys as $key) {
            $permission = AdminPermission::tryFrom((string) $key);
            if ($permission === null) {
                $shown = mb_substr((string) $key, 0, 64);
                throw new AdminRoleRefusedException('unknown_permission', ['permission' => $shown]);
            }
            $permissions[] = $permission;
        }

        return $permissions;
    }

    /**
     * @SuppressWarnings(PHPMD.StaticAccess) the catalogue is an enum: cases() lists it
     * @return list<string>
     */
    private function allKeys(): array
    {
        return array_map(
            static fn (AdminPermission $permission): string => $permission->value,
            AdminPermission::cases(),
        );
    }
}
