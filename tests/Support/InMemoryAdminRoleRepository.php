<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\ValueObjects\Status;

/** The admin roles in memory; the accounts are the users given to holders(). */
final class InMemoryAdminRoleRepository implements AdminRoleRepositoryInterface
{
    /** @var array<string, AdminRoleEntity> */
    private array $roles = [];

    /** @var list<UserEntity> */
    private array $users = [];

    public int $flushes = 0;

    public function __construct(AdminRoleEntity ...$roles)
    {
        foreach ($roles as $role) {
            $this->add($role);
        }
    }

    /** The accounts whose role the counts read. */
    public function holders(UserEntity ...$users): self
    {
        $this->users = array_values($users);

        return $this;
    }

    public function add(AdminRoleEntity $role): static
    {
        $this->roles[(string) $role->getId()] = $role;

        return $this;
    }

    public function remove(AdminRoleEntity $role): static
    {
        unset($this->roles[(string) $role->getId()]);

        return $this;
    }

    public function ofId(Id $identifier): AdminRoleEntity
    {
        return $this->roles[(string) $identifier] ?? throw new AdminRoleNotFoundException($identifier);
    }

    public function ofName(string $name): AdminRoleEntity
    {
        foreach ($this->roles as $role) {
            if ($role->getName() === $name) {
                return $role;
            }
        }

        throw new AdminRoleNotFoundException($name);
    }

    public function systemRole(): AdminRoleEntity
    {
        foreach ($this->roles as $role) {
            if ($role->isSystem()) {
                return $role;
            }
        }

        throw new AdminRoleNotFoundException(AdminRoleEntity::SYSTEM_NAME);
    }

    public function all(): array
    {
        $roles = array_values($this->roles);
        usort($roles, static fn (AdminRoleEntity $a, AdminRoleEntity $b): int
            => [$b->isSystem(), $a->getName()] <=> [$a->isSystem(), $b->getName()]);

        return $roles;
    }

    public function countAccounts(AdminRoleEntity $role): int
    {
        return count($this->accounts($role, PHP_INT_MAX));
    }

    public function countActiveAccounts(AdminRoleEntity $role): int
    {
        return count(array_filter(
            $this->accounts($role, PHP_INT_MAX),
            static fn (UserEntity $user): bool => $user->getStatus() === Status::ACTIVE,
        ));
    }

    public function accounts(AdminRoleEntity $role, int $limit = 100): array
    {
        $holders = array_filter(
            $this->users,
            static fn (UserEntity $user): bool => $user->getAdminRole()?->getId()->equals($role->getId()) === true,
        );

        return array_slice(array_values($holders), 0, $limit);
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->all());
    }

    public function slice(int $start, int $size = 20): RepositoryInterface
    {
        return $this;
    }

    public function count(): int
    {
        return count($this->roles);
    }

    public function flush(): void
    {
        $this->flushes++;
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}
