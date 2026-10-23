<?php

declare(strict_types=1);

namespace Progression\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use DateTimeImmutable;
use Override;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachSessionNotFoundException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CoachSessionRepository extends AbstractRepository implements CoachSessionRepositoryInterface
{
    private const ENTITY_CLASS = CoachSessionEntity::class;
    private const ALIAS = 'session';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(CoachSessionEntity $session): static
    {
        $this->em->persist($session);
        return $this;
    }

    #[Override]
    public function remove(CoachSessionEntity $session): static
    {
        $this->em->remove($session);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): CoachSessionEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof CoachSessionEntity) {
            return $object;
        }

        throw new CoachSessionNotFoundException($id);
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
    public function filterByGoal(LearningGoalEntity $goal): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($goal) {
            $qb->andWhere(self::ALIAS . '.goal = :goal')
                ->setParameter(':goal', $goal->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByStatus(CoachSessionStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::STRING);
        });
    }

    #[Override]
    public function generatedBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($start, $end) {
            if ($start) {
                $qb->andWhere(self::ALIAS . '.generatedAt >= :generatedStart')
                    ->setParameter(':generatedStart', $start);
            }

            if ($end) {
                $qb->andWhere(self::ALIAS . '.generatedAt <= :generatedEnd')
                    ->setParameter(':generatedEnd', $end);
            }
        });
    }

    #[Override]
    public function sortByGenerated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'generatedAt');
    }

    #[Override]
    public function filterByMinRelevance(int $min): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($min) {
            $qb->andWhere(self::ALIAS . '.relevanceScore >= :minRel')
                ->setParameter(':minRel', $min);
        });
    }

    #[Override]
    public function sumMonthlyCost(WorkspaceEntity $workspace, DateTimeInterface $monthStart): float
    {
        $total = 0.0;
        $now = new DateTimeImmutable();
        foreach ($this->filterByWorkspace($workspace)->generatedBetween($monthStart, $now) as $session) {
            $total += (float) ($session->getContent()['quality_metrics']['total_ai_cost'] ?? 0.0);
        }
        return $total;
    }
}
