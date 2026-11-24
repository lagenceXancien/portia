<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ActivityLearningSourceRepository extends AbstractRepository implements ActivityLearningSourceRepositoryInterface
{
    private const ENTITY_CLASS = ActivityLearningSourceEntity::class;
    private const ALIAS = 'source';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ActivityLearningSourceEntity $source): static
    {
        $this->em->persist($source);
        return $this;
    }

    #[Override]
    public function remove(ActivityLearningSourceEntity $source): static
    {
        $this->em->remove($source);
        return $this;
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
    public function filterByUser(UserEntity $user): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($user) {
            $qb->andWhere(self::ALIAS . '.user = :user')
                ->setParameter(':user', $user->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByType(ActivityLearningSourceType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.sourceType = :sourceType')
                ->setParameter(':sourceType', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function excludeSensitivity(SensitivityLevel $sensitivityLevel): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($sensitivityLevel) {
            $qb->andWhere(self::ALIAS . '.sensitivityLevel != :sensitivityLevel')
                ->setParameter(':sensitivityLevel', $sensitivityLevel->value, Types::STRING);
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
}
