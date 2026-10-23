<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderContextBlockRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderContextBlockRepository extends AbstractRepository implements WorkFolderContextBlockRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderContextBlockEntity::class;
    private const ALIAS = 'block';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderContextBlockEntity $block): static
    {
        $this->em->persist($block);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderContextBlockEntity $block): static
    {
        $this->em->remove($block);
        return $this;
    }

    #[Override]
    public function ofSourceKey(string $sourceKey): ?WorkFolderContextBlockEntity
    {
        $result = $this->query()
            ->andWhere(self::ALIAS . '.sourceKey = :sourceKey')
            ->setParameter(':sourceKey', $sourceKey, Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof WorkFolderContextBlockEntity ? $result : null;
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
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(':workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function excludeExternalManagedSources(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.sourceType <> :excludedManagedSource')
                ->setParameter(':excludedManagedSource', 'sharepoint_import', Types::STRING);
        });
    }

    #[Override]
    public function hashMapForFolder(WorkFolderEntity $folder): array
    {
        $rows = $this->query()
            ->select(self::ALIAS . '.sourceKey', self::ALIAS . '.contentHash')
            ->andWhere(self::ALIAS . '.folder = :folder')
            ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['sourceKey']] = (string) $row['contentHash'];
        }

        return $map;
    }

    #[Override]
    public function obsoleteForFolder(WorkFolderEntity $folder, array $sourceKeys): array
    {
        $qb = $this->query()
            ->andWhere(self::ALIAS . '.folder = :folder')
            ->andWhere(self::ALIAS . '.sourceType <> :managedExternalSource')
            ->setParameter(':managedExternalSource', 'sharepoint_import', Types::STRING)
            ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY);

        if ($sourceKeys !== []) {
            $qb->andWhere(self::ALIAS . '.sourceKey NOT IN (:sourceKeys)')
                ->setParameter(':sourceKeys', array_values($sourceKeys));
        }

        return array_values(array_filter(
            $qb->getQuery()->getResult(),
            static fn(mixed $block): bool => $block instanceof WorkFolderContextBlockEntity
        ));
    }

    #[Override]
    public function recentFirst(): Iterator
    {
        yield from $this->doSort(SortDirection::DESC, 'indexedAt');
    }
}
