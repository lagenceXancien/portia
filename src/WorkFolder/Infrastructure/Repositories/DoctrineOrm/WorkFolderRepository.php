<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderRepository extends AbstractRepository implements WorkFolderRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderEntity::class;
    private const ALIAS = 'folder';

    private ?string $sortMode = null;

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderEntity $folder): static
    {
        $this->em->persist($folder);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderEntity $folder): static
    {
        $this->em->remove($folder);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderEntity) {
            return $object;
        }

        throw new WorkFolderNotFoundException($id);
    }

    #[Override]
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity
            ? $workspace->getId()
            : $workspace;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(':workspace', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        return $this->filter(static function (QueryBuilder $qb) use ($ids) {
            if ($ids === []) {
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere(self::ALIAS . '.id.value IN (:accessIds)')
                ->setParameter(
                    'accessIds',
                    array_map(static fn(Id $id): string => $id->getValue()->getBytes(), $ids),
                    \Doctrine\DBAL\ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function excludeOwnedBy(\User\Domain\Entities\UserEntity $user): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($user) {
            $qb->andWhere(self::ALIAS . '.owner IS NULL OR ' . self::ALIAS . '.owner != :excludedOwner')
                ->setParameter('excludedOwner', $user->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByParent(WorkFolderEntity $parent): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($parent) {
            $qb->andWhere(self::ALIAS . '.parent = :parent')
                ->setParameter(':parent', $parent->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterRoot(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.parent IS NULL');
        });
    }

    #[Override]
    public function filterVisibleRoots(array $visibleIds): static
    {
        if ($visibleIds === []) {
            return $this->filterRoot();
        }

        return $this->filter(static function (QueryBuilder $qb) use ($visibleIds) {
            $qb->andWhere(self::ALIAS . '.parent IS NULL OR IDENTITY(' . self::ALIAS . '.parent) NOT IN (:visibleParents)')
                ->setParameter(
                    'visibleParents',
                    array_map(static fn(Id $id): string => $id->getValue()->getBytes(), $visibleIds),
                    \Doctrine\DBAL\ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function filterNotTrashed(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.deletedAt IS NULL');
        });
    }

    #[Override]
    public function filterTrashed(): static
    {
        // Every list starts with « not deleted » (AbstractRepository): the trash asked for both and stayed
        // empty (18/11). Only that condition goes; the workspace and the other filters already set stay.
        return $this->filter(static function (QueryBuilder $qb) {
            $where = $qb->getDQLPart('where');
            $parts = $where instanceof Andx ? $where->getParts() : array_filter([$where]);
            $qb->resetDQLPart('where');
            foreach ($parts as $part) {
                if ((string) $part !== self::ALIAS . '.deletedAt IS NULL') {
                    $qb->andWhere($part);
                }
            }
            $qb->andWhere(self::ALIAS . '.deletedAt IS NOT NULL');
        });
    }

    #[Override]
    public function filterUnfiled(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.type = :unfiledType')
                ->andWhere(self::ALIAS . '.parent IS NULL')
                ->setParameter(':unfiledType', WorkFolderType::PROJECT->value, Types::STRING);
        });
    }

    #[Override]
    public function filterActionable(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(
                $qb->expr()->orX(
                    'EXISTS (
                        SELECT 1
                        FROM ' . WorkFolderTaskEntity::class . ' actionableTask
                        WHERE actionableTask.folder = ' . self::ALIAS . '
                        AND actionableTask.status != :actionableTaskDone
                        AND actionableTask.status != :actionableTaskCancelled
                    )',
                    'EXISTS (
                        SELECT 1
                        FROM ' . WorkFolderItemEntity::class . ' actionableItem
                        WHERE actionableItem.folder = ' . self::ALIAS . '
                        AND actionableItem.type IN (:actionableItemTypes)
                    )'
                )
            )
                ->setParameter(':actionableTaskDone', WorkFolderTaskStatus::DONE->value, Types::STRING)
                ->setParameter(':actionableTaskCancelled', WorkFolderTaskStatus::CANCELLED->value, Types::STRING)
                ->setParameter(':actionableItemTypes', [
                    WorkFolderItemType::NOTE->value,
                    WorkFolderItemType::ARTIFACT->value,
                ]);
        });
    }

    #[Override]
    public function filterByType(WorkFolderType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.type = :type')
                ->setParameter(':type', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByTypes(array $types): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($types) {
            $qb->andWhere(self::ALIAS . '.type IN (:types)')
                ->setParameter(
                    ':types',
                    array_map(static fn(WorkFolderType $type): string => $type->value, $types)
                );
        });
    }

    #[Override]
    public function filterByStatus(WorkFolderStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::STRING);
        });
    }

    #[Override]
    public function search(string $query): static
    {
        // A folder is also found by the name of a folder above it: searching
        // the client's name lists its projects and subfolders too.
        // ponytail: the first 2000 descendants of matching folders; a join on
        // work_folder_closure in DQL (mapped entity) if a tree grows past that.
        $below = $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT c.descendant_folder_id FROM work_folder_closure c'
            . ' JOIN work_folder a ON a.id = c.ancestor_folder_id'
            . ' WHERE c.depth > 0 AND a.name LIKE :search LIMIT 2000',
            ['search' => '%' . $query . '%'],
        );

        return $this->filter(static function (QueryBuilder $qb) use ($query, $below) {
            $match = $qb->expr()->orX(
                self::ALIAS . '.name LIKE :search',
                self::ALIAS . '.summary LIKE :search'
            );
            if ($below !== []) {
                $match->add(self::ALIAS . '.id.value IN (:searchBelow)');
                $qb->setParameter('searchBelow', $below, \Doctrine\DBAL\ArrayParameterType::BINARY);
            }
            $qb->andWhere($match)->setParameter(':search', '%' . $query . '%');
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
        $cloned = $this->doSort($dir, 'createdAt');
        $cloned->sortMode = 'created';

        return $cloned;
    }

    #[Override]
    public function sortByUpdated(SortDirection $dir): static
    {
        $cloned = $this->doSort($dir, 'updatedAt');
        $cloned->sortMode = 'updated';

        return $cloned;
    }

    #[Override]
    public function sortByName(SortDirection $dir): static
    {
        $cloned = $this->doSort($dir, 'name');
        $cloned->sortMode = 'name';

        return $cloned;
    }

    #[Override]
    public function startingAfter(WorkFolderEntity $cursor): Iterator
    {
        return $this->doStartingAfter(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function endingBefore(WorkFolderEntity $cursor): Iterator
    {
        return $this->doEndingBefore(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function recentFirst(): Iterator
    {
        yield from $this->sortByCreated(SortDirection::DESC);
    }

    private function getCompareValue(WorkFolderEntity $cursor): null|string|DateTimeInterface
    {
        return match ($this->sortMode) {
            'created' => $cursor->getCreatedAt(),
            'updated' => $cursor->getUpdatedAt(),
            'name' => $cursor->getName(),
            default => null,
        };
    }
}
