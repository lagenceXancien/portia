<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\LearningMemoryCardNotFoundException;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class LearningMemoryCardRepository extends AbstractRepository implements LearningMemoryCardRepositoryInterface
{
    private const ENTITY_CLASS = LearningMemoryCardEntity::class;
    private const ALIAS = 'memory';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(LearningMemoryCardEntity $card): static
    {
        $this->em->persist($card);
        return $this;
    }

    #[Override]
    public function remove(LearningMemoryCardEntity $card): static
    {
        $this->em->remove($card);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): LearningMemoryCardEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof LearningMemoryCardEntity) {
            return $object;
        }

        throw new LearningMemoryCardNotFoundException($id);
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
            $qb->andWhere(self::ALIAS . '.sourceSession = :session')
                ->setParameter(':session', $session->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function dueBefore(DateTimeInterface $date): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($date) {
            $qb->andWhere(self::ALIAS . '.nextReviewAt IS NOT NULL')
                ->andWhere(self::ALIAS . '.nextReviewAt <= :date')
                ->setParameter(':date', DateTime::createFromInterface($date), Types::DATETIME_MUTABLE);
        });
    }

    #[Override]
    public function nextReviewFirst(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.nextReviewAt', 'ASC')
                ->addOrderBy(self::ALIAS . '.createdAt', 'ASC');
        });
    }
}
