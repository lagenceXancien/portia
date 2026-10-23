<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderItemRepository extends AbstractRepository implements WorkFolderItemRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderItemEntity::class;
    private const ALIAS = 'item';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderItemEntity $item): static
    {
        $this->em->persist($item);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderItemEntity $item): static
    {
        $this->em->remove($item);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderItemEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderItemEntity) {
            return $object;
        }

        throw new WorkFolderItemNotFoundException($id);
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($workspace) {
            $qb->join(self::ALIAS . '.folder', 'folder')
                ->andWhere('folder.workspace = :workspace')
                ->setParameter(':workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByType(WorkFolderItemType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.type = :type')
                ->setParameter(':type', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($start, $end) {
            if ($start) {
                $qb->andWhere(self::ALIAS . '.createdAt >= :createdStart')
                    ->setParameter(':createdStart', $start);
            }

            if ($end) {
                $qb->andWhere(self::ALIAS . '.createdAt <= :createdEnd')
                    ->setParameter(':createdEnd', $end);
            }
        });
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }

    #[Override]
    public function recentFirst(): Iterator
    {
        yield from $this->doSort(SortDirection::DESC, 'createdAt');
    }
}
