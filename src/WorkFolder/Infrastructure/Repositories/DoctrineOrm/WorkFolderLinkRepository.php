<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderLinkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

class WorkFolderLinkRepository extends AbstractRepository implements WorkFolderLinkRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderLinkEntity::class;
    private const ALIAS = 'link';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderLinkEntity $link): static
    {
        $this->em->persist($link);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderLinkEntity $link): static
    {
        $this->em->remove($link);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderLinkEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderLinkEntity) {
            return $object;
        }

        throw new WorkFolderLinkNotFoundException($id);
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), Types::STRING);
        });
    }

    #[Override]
    public function filterFolderLevel(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.task IS NULL');
        });
    }

    #[Override]
    public function filterTaskLevel(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.task IS NOT NULL');
        });
    }

    #[Override]
    public function filterByTask(WorkFolderTaskEntity $task): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($task) {
            $qb->andWhere(self::ALIAS . '.task = :task')
                ->setParameter(':task', $task->getId()->getValue()->getBytes(), Types::STRING);
        });
    }

    #[Override]
    public function filterByType(WorkFolderLinkType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.type = :type')
                ->setParameter(':type', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByResource(WorkFolderLinkType $type, Id $resourceId): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type, $resourceId) {
            $qb->andWhere(self::ALIAS . '.type = :type')
                ->andWhere(self::ALIAS . '.resourceId = :resource_id')
                ->setParameter(':type', $type->value, Types::STRING)
                ->setParameter(':resource_id', $resourceId->getValue()->getBytes(), Types::STRING);
        });
    }

    #[Override]
    public function recentFirst(): Iterator
    {
        yield from $this->doSort(SortDirection::DESC, 'createdAt');
    }
}
