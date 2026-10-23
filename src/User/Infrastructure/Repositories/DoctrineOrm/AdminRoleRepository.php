<?php

declare(strict_types=1);

namespace User\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;

class AdminRoleRepository extends AbstractRepository implements AdminRoleRepositoryInterface
{
    private const ENTITY_CLASS = AdminRoleEntity::class;
    private const ALIAS = 'admin_role';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(AdminRoleEntity $role): static
    {
        $this->em->persist($role);

        return $this;
    }

    #[Override]
    public function remove(AdminRoleEntity $role): static
    {
        $this->em->remove($role);

        return $this;
    }

    #[Override]
    public function ofId(Id $identifier): AdminRoleEntity
    {
        $role = $this->em->find(self::ENTITY_CLASS, $identifier);
        if ($role instanceof AdminRoleEntity) {
            return $role;
        }

        throw new AdminRoleNotFoundException($identifier);
    }

    #[Override]
    public function ofName(string $name): AdminRoleEntity
    {
        $role = $this->em->getRepository(self::ENTITY_CLASS)->findOneBy(['name' => $name]);
        if ($role instanceof AdminRoleEntity) {
            return $role;
        }

        throw new AdminRoleNotFoundException($name);
    }

    #[Override]
    public function systemRole(): AdminRoleEntity
    {
        $role = $this->em->getRepository(self::ENTITY_CLASS)->findOneBy(['isSystem' => true]);
        if ($role instanceof AdminRoleEntity) {
            return $role;
        }

        throw new AdminRoleNotFoundException(AdminRoleEntity::SYSTEM_NAME);
    }
}
