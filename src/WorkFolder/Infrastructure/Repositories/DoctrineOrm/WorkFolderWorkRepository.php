<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderWorkEntity;
use WorkFolder\Domain\Exceptions\WorkFolderWorkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class WorkFolderWorkRepository extends AbstractRepository implements WorkFolderWorkRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderWorkEntity::class;
    private const ALIAS = 'work';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderWorkEntity $work): static
    {
        $this->em->persist($work);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderWorkEntity $work): static
    {
        $this->em->remove($work);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderWorkEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderWorkEntity) {
            return $object;
        }

        throw new WorkFolderWorkNotFoundException($id);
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
    public function filterByState(WorkFolderWorkState $state): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($state) {
            $qb->andWhere(self::ALIAS . '.state = :state')
                ->setParameter(':state', $state->value, Types::STRING);
        });
    }

    #[Override]
    public function dueFirst(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.dueAt', 'ASC')
                ->addOrderBy(self::ALIAS . '.createdAt', 'DESC')
                ->addOrderBy(self::ALIAS . '.id.value', 'DESC');
        });
    }

    #[Override]
    public function recentFirst(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.createdAt', 'DESC')
                ->addOrderBy(self::ALIAS . '.id.value', 'DESC');
        });
    }
}
