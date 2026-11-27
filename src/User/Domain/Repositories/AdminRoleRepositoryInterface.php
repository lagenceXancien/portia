<?php

declare(strict_types=1);

namespace User\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;

interface AdminRoleRepositoryInterface extends RepositoryInterface
{
    public function add(AdminRoleEntity $role): static;

    public function remove(AdminRoleEntity $role): static;

    /** @throws AdminRoleNotFoundException */
    public function ofId(Id $identifier): AdminRoleEntity;

    /** @throws AdminRoleNotFoundException */
    public function ofName(string $name): AdminRoleEntity;

    /**
     * The system role, « Super administrateur », created by the migration.
     *
     * @throws AdminRoleNotFoundException when the migration has not run
     */
    public function systemRole(): AdminRoleEntity;

    /** @return list<AdminRoleEntity> Every role, the system one first, then by name. */
    public function all(): array;

    /** How many accounts hold the role, whatever their status (lot 3). */
    public function countAccounts(AdminRoleEntity $role): int;

    /** How many active, not erased accounts hold the role: the « last super administrator » rule. */
    public function countActiveAccounts(AdminRoleEntity $role): int;

    /** @return list<UserEntity> The accounts that hold the role, by name, at most $limit. */
    public function accounts(AdminRoleEntity $role, int $limit = 100): array;
}
