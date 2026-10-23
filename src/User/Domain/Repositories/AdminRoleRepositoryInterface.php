<?php

declare(strict_types=1);

namespace User\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\AdminRoleEntity;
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
}
