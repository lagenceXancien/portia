<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachGenerationAttemptRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class CoachGenerationAttemptRepository extends AbstractRepository implements CoachGenerationAttemptRepositoryInterface
{
    private const ENTITY_CLASS = CoachGenerationAttemptEntity::class;
    private const ALIAS = 'attempt';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(CoachGenerationAttemptEntity $attempt): static
    {
        $this->em->persist($attempt);
        return $this;
    }

    #[Override]
    public function remove(CoachGenerationAttemptEntity $attempt): static
    {
        $this->em->remove($attempt);
        return $this;
    }

    #[Override]
    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($goal) {
            $qb->andWhere(self::ALIAS . '.goal = :goal')
                ->setParameter(':goal', $goal->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByStatus(CoachGenerationStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::STRING);
        });
    }

    #[Override]
    public function recentFirst(): static
    {
        return $this->doSort(SortDirection::DESC, 'createdAt');
    }
}
