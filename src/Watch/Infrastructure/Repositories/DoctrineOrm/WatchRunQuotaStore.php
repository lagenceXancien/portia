<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Watch\Application\Services\WatchRunQuotaStoreInterface;
use Watch\Domain\Entities\WatchRunEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WatchRunQuotaStore implements WatchRunQuotaStoreInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function usageForPeriod(
        DateTimeImmutable $periodStart,
        WorkspaceEntity $workspace,
    ): array {
        $periodEnd = $periodStart->modify('first day of next month midnight');
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT '
            . 'COALESCE(SUM(r.provider_credits_reserved), 0) AS reserved, '
            . 'COALESCE(SUM(r.provider_credits_committed), 0) AS committed '
            . 'FROM watch_run r '
            . 'INNER JOIN watch w ON w.id = r.watch_id '
            . 'WHERE w.workspace_id = :workspace '
            . 'AND r.quota_period_start >= :period_start '
            . 'AND r.quota_period_start < :period_end',
            [
                'workspace' => $workspace->getId()->getValue()->getBytes(),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
            ],
            [
                'workspace' => Types::BINARY,
                'period_start' => Types::DATETIME_IMMUTABLE,
                'period_end' => Types::DATETIME_IMMUTABLE,
            ],
        ) ?: [];

        return [
            'reserved' => (float) ($row['reserved'] ?? 0),
            'committed' => (float) ($row['committed'] ?? 0),
        ];
    }

    public function expiredReservations(DateTimeImmutable $now, int $limit = 100): Iterator
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('run')
            ->from(WatchRunEntity::class, 'run')
            ->andWhere('run.quota.status = :reserved')
            ->andWhere('run.quota.expiresAt IS NOT NULL')
            ->andWhere('run.quota.expiresAt <= :now')
            ->setParameter('reserved', WatchRunEntity::QUOTA_RESERVED, Types::STRING)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy('run.quota.expiresAt', 'ASC')
            ->setMaxResults(max(1, min(1000, $limit)))
            ->getQuery();
        foreach ($query->toIterable() as $run) {
            if ($run instanceof WatchRunEntity) {
                yield $run;
            }
        }
    }
}
