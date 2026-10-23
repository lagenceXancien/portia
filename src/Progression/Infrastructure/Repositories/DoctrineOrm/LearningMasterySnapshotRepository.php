<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Exceptions\LearningMasterySnapshotNotFoundException;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class LearningMasterySnapshotRepository extends AbstractRepository implements LearningMasterySnapshotRepositoryInterface
{
    private const ENTITY_CLASS = LearningMasterySnapshotEntity::class;
    private const ALIAS = 'snapshot';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(LearningMasterySnapshotEntity $snapshot): static
    {
        $this->em->persist($snapshot);
        return $this;
    }

    #[Override]
    public function remove(LearningMasterySnapshotEntity $snapshot): static
    {
        $this->em->remove($snapshot);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): LearningMasterySnapshotEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof LearningMasterySnapshotEntity) {
            return $object;
        }

        throw new LearningMasterySnapshotNotFoundException($id);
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
    public function filterByTargetKey(string $targetKey): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($targetKey) {
            $qb->andWhere(self::ALIAS . '.targetKey = :targetKey')
                ->setParameter(':targetKey', trim($targetKey));
        });
    }
}
