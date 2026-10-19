<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\ValueObjects\WatchDeliveryStatus;

final class WatchDigestRepository extends AbstractRepository implements WatchDigestRepositoryInterface
{
    private const ALIAS = 'watchDigest';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchDigestEntity::class, self::ALIAS);
    }

    public function add(WatchDigestEntity $digest): static
    {
        $this->em->persist($digest);
        return $this;
    }

    public function find(Id $identifier): ?WatchDigestEntity
    {
        $entity = $this->em->find(WatchDigestEntity::class, $identifier);
        return $entity instanceof WatchDigestEntity ? $entity : null;
    }

    public function findWindow(WatchEntity $watch, DateTimeInterface $start, DateTimeInterface $end): ?WatchDigestEntity
    {
        $entity = $this->em->getRepository(WatchDigestEntity::class)->findOneBy([
            'watch' => $watch,
            'windowStart' => $start,
            'windowEnd' => $end,
        ]);
        return $entity instanceof WatchDigestEntity ? $entity : null;
    }

    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.windowEnd', 'DESC');
        });
    }

    public function pendingDelivery(int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status IN (:statuses)')
            ->andWhere(self::ALIAS . '.scheduledAt <= :now')
            ->setParameter('statuses', [
                WatchDeliveryStatus::PENDING->value,
                WatchDeliveryStatus::DELIVERING->value,
                WatchDeliveryStatus::FAILED->value,
            ])
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->orderBy(self::ALIAS . '.scheduledAt', 'ASC')
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery();

        foreach ($query->toIterable() as $digest) {
            if ($digest instanceof WatchDigestEntity) {
                yield $digest;
            }
        }
    }
}
