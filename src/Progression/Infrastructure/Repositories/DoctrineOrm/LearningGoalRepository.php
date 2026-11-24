<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningGoalNotFoundException;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class LearningGoalRepository extends AbstractRepository implements LearningGoalRepositoryInterface
{
    private const ENTITY_CLASS = LearningGoalEntity::class;
    private const ALIAS = 'goal';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(LearningGoalEntity $goal): static
    {
        $this->em->persist($goal);
        return $this;
    }

    #[Override]
    public function remove(LearningGoalEntity $goal): static
    {
        $this->em->remove($goal);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): LearningGoalEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof LearningGoalEntity) {
            return $object;
        }

        throw new LearningGoalNotFoundException($id);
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
    public function filterByStatus(GoalStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByType(GoalType $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.goalType = :goalType')
                ->setParameter(':goalType', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }
}
