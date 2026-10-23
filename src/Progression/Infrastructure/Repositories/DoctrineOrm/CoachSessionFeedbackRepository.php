<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class CoachSessionFeedbackRepository extends AbstractRepository implements CoachSessionFeedbackRepositoryInterface
{
    private const ENTITY_CLASS = CoachSessionFeedbackEntity::class;
    private const ALIAS = 'feedback';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(CoachSessionFeedbackEntity $feedback): static
    {
        $this->em->persist($feedback);
        return $this;
    }

    #[Override]
    public function remove(CoachSessionFeedbackEntity $feedback): static
    {
        $this->em->remove($feedback);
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
    public function filterBySession(CoachSessionEntity $session): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($session) {
            $qb->andWhere(self::ALIAS . '.session = :session')
                ->setParameter(':session', $session->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function recentFirst(): static
    {
        return $this->doSort(SortDirection::DESC, 'createdAt');
    }
}
