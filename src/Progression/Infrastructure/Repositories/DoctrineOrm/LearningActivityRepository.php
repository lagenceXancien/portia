<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityNotFoundException;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class LearningActivityRepository extends AbstractRepository implements LearningActivityRepositoryInterface
{
    private const ENTITY_CLASS = LearningActivityEntity::class;
    private const ALIAS = 'activity';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(LearningActivityEntity $activity): static
    {
        $this->em->persist($activity);
        return $this;
    }

    #[Override]
    public function remove(LearningActivityEntity $activity): static
    {
        $this->em->remove($activity);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): LearningActivityEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof LearningActivityEntity) {
            return $object;
        }

        throw new LearningActivityNotFoundException($id);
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
    public function filterByStatus(LearningActivityStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value);
        });
    }

    #[Override]
    public function manualOrder(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.position', 'ASC')
                ->addOrderBy(self::ALIAS . '.createdAt', 'ASC')
                ->addOrderBy(self::ALIAS . '.id.value', 'ASC');
        });
    }
}
