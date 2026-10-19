<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchRepository extends AbstractWatchRepository implements WatchRepositoryInterface
{
    private const ALIAS = 'watch';

    public function add(WatchEntity $watch): static
    {
        $this->em->persist($watch);
        return $this;
    }
    public function remove(WatchEntity $watch): static
    {
        $this->em->remove($watch);
        return $this;
    }

    public function find(Id $identifier): ?WatchEntity
    {
        $entity = $this->em->find(WatchEntity::class, $identifier);
        return $entity instanceof WatchEntity ? $entity : null;
    }

    public function findByLegacyWebMonitorId(Id $identifier): ?WatchEntity
    {
        $entity = $this->em->getRepository(WatchEntity::class)->findOneBy([
            'legacyWebMonitorId' => $identifier->getValue(),
        ]);
        return $entity instanceof WatchEntity ? $entity : null;
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder): void {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter('folder', $folder->getId()->getValue()->getBytes(), Types::BINARY);
        });
    }

    public function dueActive(int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status = :status')
            ->andWhere(self::ALIAS . '.nextRunAt <= :now')
            ->setParameter('status', WatchStatus::ACTIVE->value, Types::STRING)
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery();

        foreach ($query->toIterable() as $watch) {
            if ($watch instanceof WatchEntity) {
                yield $watch;
            }
        }
    }

    public function dueDigests(DateTimeImmutable $now, int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status = :status')
            ->andWhere(self::ALIAS . '.digestEnabled = :enabled')
            ->andWhere(self::ALIAS . '.nextDigestAt <= :now')
            ->setParameter('status', WatchStatus::ACTIVE->value, Types::STRING)
            ->setParameter('enabled', true, Types::BOOLEAN)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy(self::ALIAS . '.nextDigestAt', 'ASC')
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery();

        foreach ($query->toIterable() as $watch) {
            if ($watch instanceof WatchEntity) {
                yield $watch;
            }
        }
    }

    public function countActiveByWorkspace(WorkspaceEntity $workspace): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(w.identifier.value)')
            ->from(WatchEntity::class, 'w')
            ->andWhere('w.workspace = :workspace')
            ->andWhere('w.status = :status')
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('status', WatchStatus::ACTIVE->value, Types::STRING)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countByStatus(WatchStatus $status): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(w.identifier.value)')
            ->from(WatchEntity::class, 'w')->andWhere('w.status = :status')
            ->setParameter('status', $status->value, Types::STRING)->getQuery()->getSingleScalarResult();
    }

    /**
     * Health only describes watches that still run: a paused or archived watch
     * keeps its last health value forever and would otherwise keep the Admin
     * diagnostic red long after it stopped mattering.
     */
    public function countByHealth(WatchHealth $health): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(w.identifier.value)')
            ->from(WatchEntity::class, 'w')
            ->andWhere('w.health = :health')
            ->andWhere('w.status = :active')
            ->setParameter('health', $health->value, Types::STRING)
            ->setParameter('active', WatchStatus::ACTIVE->value, Types::STRING)
            ->getQuery()->getSingleScalarResult();
    }
}
