<?php

declare(strict_types=1);

namespace User\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\ValueObjects\Status;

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

    #[Override]
    public function all(): array
    {
        /** @var list<AdminRoleEntity> */
        return $this->em->getRepository(self::ENTITY_CLASS)->findBy([], ['isSystem' => 'DESC', 'name' => 'ASC']);
    }

    #[Override]
    public function countAccounts(AdminRoleEntity $role): int
    {
        return (int) $this->accountsOf($role)->select('COUNT(u)')->getQuery()->getSingleScalarResult();
    }

    #[Override]
    public function countActiveAccounts(AdminRoleEntity $role): int
    {
        return (int) $this->accountsOf($role)
            ->select('COUNT(u)')
            ->andWhere('u.status = :active')
            ->setParameter('active', Status::ACTIVE->value, Types::SMALLINT)
            ->getQuery()
            ->getSingleScalarResult();
    }

    #[Override]
    public function accounts(AdminRoleEntity $role, int $limit = 100): array
    {
        /** @var list<UserEntity> */
        return $this->accountsOf($role)
            ->orderBy('u.firstName.value', 'ASC')
            ->addOrderBy('u.lastName.value', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();
    }

    /** The accounts that hold the role and are not erased. */
    private function accountsOf(AdminRoleEntity $role): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.adminRole = :role')
            ->andWhere('u.erasedAt IS NULL')
            // The column holds the binary UUID: the entity alone would be bound as text.
            ->setParameter('role', $role->getId()->getValue()->getBytes(), Types::BINARY);
    }
}
