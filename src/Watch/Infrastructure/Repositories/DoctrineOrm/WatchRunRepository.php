<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchRunRepository extends AbstractRepository implements WatchRunRepositoryInterface
{
    private const ALIAS = 'watchRun';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchRunEntity::class, self::ALIAS);
    }

    public function add(WatchRunEntity $run): static
    {
        $this->em->persist($run);
        return $this;
    }

    public function find(Id $identifier): ?WatchRunEntity
    {
        $entity = $this->em->find(WatchRunEntity::class, $identifier);
        return $entity instanceof WatchRunEntity ? $entity : null;
    }

    public function findByIdempotencyKey(WatchEntity $watch, string $key): ?WatchRunEntity
    {
        $entity = $this->em->getRepository(WatchRunEntity::class)->findOneBy([
            'watch' => $watch,
            'idempotencyKey' => $key,
        ]);
        return $entity instanceof WatchRunEntity ? $entity : null;
    }

    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.createdAt', 'DESC');
        });
    }

    public function failedOrPartial(int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status IN (:statuses)')
            ->setParameter('statuses', [WatchRunStatus::FAILED->value, WatchRunStatus::PARTIAL->value])
            ->orderBy(self::ALIAS . '.createdAt', 'DESC')
            ->setMaxResults(max(1, min(500, $limit)))
            ->getQuery();
        foreach ($query->toIterable() as $run) {
            if ($run instanceof WatchRunEntity) {
                yield $run;
            }
        }
    }

    public function pipelineArtifactsExpiredBefore(DateTimeImmutable $before, int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.artifactPurgeAt IS NULL')
            ->andWhere(self::ALIAS . '.completedAt IS NOT NULL')
            ->andWhere(self::ALIAS . '.completedAt <= :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->orderBy(self::ALIAS . '.completedAt', 'ASC')
            ->setMaxResults(max(1, min(1000, $limit)))
            ->getQuery();
        foreach ($query->toIterable() as $run) {
            if ($run instanceof WatchRunEntity) {
                yield $run;
            }
        }
    }

    public function usageSince(DateTimeImmutable $since, ?WorkspaceEntity $workspace = null): array
    {
        $connection = $this->em->getConnection();
        $sqlite = $connection->getDatabasePlatform() instanceof SQLitePlatform;
        $jsonValue = static fn(string $name): string => $sqlite
            ? "COALESCE(CAST(json_extract(r.usage, '$.{$name}') AS REAL), 0)"
            : "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(r.usage, '$.{$name}')) AS DECIMAL(20,4)), 0)";
        $sql = sprintf(
            'SELECT SUM(%s) AS provider_requests, SUM(%s) AS provider_credits,'
            . ' SUM(%s) AS provider_duration_ms FROM watch_run r',
            $jsonValue('provider_requests'),
            $jsonValue('provider_credits'),
            $jsonValue('provider_duration_ms'),
        );
        $params = ['since' => $since];
        $types = ['since' => Types::DATETIME_IMMUTABLE];
        if ($workspace !== null) {
            $sql .= ' INNER JOIN watch w ON w.id = r.watch_id';
            $params['workspace'] = $workspace->getId()->getValue()->getBytes();
            $types['workspace'] = Types::BINARY;
        }
        $sql .= ' WHERE r.created_at >= :since';
        if ($workspace !== null) {
            $sql .= ' AND w.workspace_id = :workspace';
        }
        $row = $connection->fetchAssociative($sql, $params, $types) ?: [];
        return [
            'provider_requests' => (int) ($row['provider_requests'] ?? 0),
            'provider_credits' => (int) ($row['provider_credits'] ?? 0),
            'provider_duration_ms' => (int) ($row['provider_duration_ms'] ?? 0),
        ];
    }

    public function countByStatusSince(WatchRunStatus $status, DateTimeImmutable $since): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(run.identifier.value)')->from(WatchRunEntity::class, 'run')
            ->andWhere('run.status = :status')->andWhere('run.createdAt >= :since')
            ->setParameter('status', $status->value, Types::STRING)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->getQuery()->getSingleScalarResult();
    }
}
