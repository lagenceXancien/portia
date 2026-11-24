<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityAttemptNotFoundException;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class LearningActivityAttemptRepository extends AbstractRepository implements LearningActivityAttemptRepositoryInterface
{
    private const ENTITY_CLASS = LearningActivityAttemptEntity::class;
    private const ALIAS = 'attempt';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(LearningActivityAttemptEntity $attempt): static
    {
        $this->em->persist($attempt);
        return $this;
    }

    #[Override]
    public function remove(LearningActivityAttemptEntity $attempt): static
    {
        $this->em->remove($attempt);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): LearningActivityAttemptEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof LearningActivityAttemptEntity) {
            return $object;
        }

        throw new LearningActivityAttemptNotFoundException($id);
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
    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($session) {
            $qb->andWhere(self::ALIAS . '.session = :session')
                ->setParameter(':session', $session->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByActivity(LearningActivityEntity $activity): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($activity) {
            $qb->andWhere(self::ALIAS . '.activity = :activity')
                ->setParameter(':activity', $activity->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function recentFirst(): static
    {
        return $this->doSort(SortDirection::DESC, 'createdAt');
    }
}
