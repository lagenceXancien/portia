<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Repositories\DoctrineOrm;

use Composio\Domain\Entities\ComposioExecutionEntity;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;

final class ComposioExecutionRepository implements ComposioExecutionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ComposioExecutionEntity $execution): void
    {
        $this->entityManager->persist($execution);
    }

    /** @return list<ComposioExecutionEntity> */
    public function recent(int $limit): array
    {
        /** @var list<ComposioExecutionEntity> */
        return $this->entityManager
            ->createQueryBuilder()
            ->select('e')
            ->from(ComposioExecutionEntity::class, 'e')
            ->orderBy('e.createdAt', 'DESC')
            ->setMaxResults(max(1, min($limit, 200)))
            ->getQuery()
            ->getResult();
    }

    /** @return array{total:int,failed:int,workspaces:int} */
    public function summarySince(DateTimeImmutable $since): array
    {
        $row = $this->entityManager
            ->createQueryBuilder()
            // `e.id` is an embedded value object, so the countable field is
            // `e.id.value` — every other repository here spells it that way.
            ->select(
                'COUNT(e.id.value) AS total',
                'SUM(CASE WHEN e.succeeded = false THEN 1 ELSE 0 END) AS failed',
                'COUNT(DISTINCT IDENTITY(e.workspace)) AS workspaces',
            )
            ->from(ComposioExecutionEntity::class, 'e')
            ->where('e.createdAt >= :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleResult();

        return [
            'total' => (int) $row['total'],
            'failed' => (int) $row['failed'],
            'workspaces' => (int) $row['workspaces'],
        ];
    }

    public function countSince(Id $workspaceId, DateTimeImmutable $since): int
    {
        return (int) $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(e.id.value)')
            ->from(ComposioExecutionEntity::class, 'e')
            ->where('e.workspace = :workspace')
            ->andWhere('e.createdAt >= :since')
            ->setParameter('workspace', $workspaceId)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
