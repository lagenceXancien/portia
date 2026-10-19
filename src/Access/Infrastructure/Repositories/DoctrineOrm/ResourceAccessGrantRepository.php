<?php

declare(strict_types=1);

namespace Access\Infrastructure\Repositories\DoctrineOrm;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ResourceAccessGrantRepository extends AbstractRepository implements ResourceAccessGrantRepositoryInterface
{
    private const ENTITY_CLASS = ResourceAccessGrantEntity::class;
    private const ALIAS = 'access_grant';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ResourceAccessGrantEntity $grant): static
    {
        $this->em->persist($grant);
        return $this;
    }

    #[Override]
    public function remove(ResourceAccessGrantEntity $grant): static
    {
        $this->em->remove($grant);
        return $this;
    }

    #[Override]
    public function ofResource(ResourceType $type, Id $resourceId): array
    {
        return $this->query()
            ->andWhere(self::ALIAS . '.resourceType = :resourceType')
            ->andWhere(self::ALIAS . '.resourceId = :resourceId')
            ->setParameter('resourceType', $type->canonical()->value)
            ->setParameter('resourceId', $resourceId->getValue()->getBytes(), Types::BINARY)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findOne(
        ResourceType $type,
        Id $resourceId,
        PrincipalType $principalType,
        Id $principalId,
        string $originKey = ResourceAccessGrantEntity::DIRECT_ORIGIN,
    ): ?ResourceAccessGrantEntity {
        return $this->query()
            ->andWhere(self::ALIAS . '.resourceType = :resourceType')
            ->andWhere(self::ALIAS . '.resourceId = :resourceId')
            ->andWhere(self::ALIAS . '.principalType = :principalType')
            ->andWhere(self::ALIAS . '.principalId = :principalId')
            ->andWhere(self::ALIAS . '.originKey = :originKey')
            ->setParameter('resourceType', $type->canonical()->value)
            ->setParameter('resourceId', $resourceId->getValue()->getBytes(), Types::BINARY)
            ->setParameter('principalType', $principalType->value)
            ->setParameter('principalId', $principalId->getValue()->getBytes(), Types::BINARY)
            ->setParameter('originKey', $originKey)
            ->getQuery()
            ->getOneOrNullResult();
    }

    #[Override]
    public function ofWorkspace(WorkspaceEntity $workspace): array
    {
        return $this->query()
            ->andWhere(self::ALIAS . '.workspace = :workspace')
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), Types::BINARY)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function ofOrigin(string $originKey): array
    {
        return $this->query()
            ->andWhere(self::ALIAS . '.originKey = :originKey')
            ->setParameter('originKey', $originKey)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function removeOrigin(string $originKey): int
    {
        return $this->em->createQueryBuilder()
            ->delete(self::ENTITY_CLASS, self::ALIAS)
            ->where(self::ALIAS . '.originKey = :originKey')
            ->setParameter('originKey', $originKey)
            ->getQuery()
            ->execute();
    }

    #[Override]
    public function removeDirectUser(WorkspaceEntity $workspace, Id $userId): int
    {
        return $this->em->createQueryBuilder()
            ->delete(self::ENTITY_CLASS, self::ALIAS)
            ->where(self::ALIAS . '.workspace = :workspace')
            ->andWhere(self::ALIAS . '.principalType = :principalType')
            ->andWhere(self::ALIAS . '.principalId = :principalId')
            ->andWhere(self::ALIAS . '.originKey = :originKey')
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('principalType', PrincipalType::USER->value)
            ->setParameter('principalId', $userId->getValue()->getBytes(), Types::BINARY)
            ->setParameter('originKey', ResourceAccessGrantEntity::DIRECT_ORIGIN)
            ->getQuery()
            ->execute();
    }
}
