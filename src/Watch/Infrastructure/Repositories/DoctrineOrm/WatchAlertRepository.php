<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\ValueObjects\WatchDeliveryStatus;

final class WatchAlertRepository extends AbstractRepository implements WatchAlertRepositoryInterface
{
    private const ALIAS = 'watchAlert';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchAlertEntity::class, self::ALIAS);
    }

    public function add(WatchAlertEntity $alert): static
    {
        $this->em->persist($alert);
        return $this;
    }

    public function find(Id $identifier): ?WatchAlertEntity
    {
        $entity = $this->em->find(WatchAlertEntity::class, $identifier);
        return $entity instanceof WatchAlertEntity ? $entity : null;
    }

    public function findBySignal(WatchSignalEntity $signal): ?WatchAlertEntity
    {
        $entity = $this->em->getRepository(WatchAlertEntity::class)->findOneBy(['signal' => $signal]);
        return $entity instanceof WatchAlertEntity ? $entity : null;
    }

    public function findActiveSemantic(
        WatchEntity $watch,
        string $semanticKey,
        DateTimeInterface $referenceTime,
    ): ?WatchAlertEntity {
        $entity = $this->em->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(WatchAlertEntity::class, self::ALIAS)
            ->andWhere(self::ALIAS . '.watch = :watch')
            ->andWhere(self::ALIAS . '.semanticKey = :semanticKey')
            ->andWhere(self::ALIAS . '.dedupUntil > :at')
            ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('semanticKey', $semanticKey, Types::STRING)
            ->setParameter('at', $referenceTime, Types::DATETIME_IMMUTABLE)
            ->orderBy(self::ALIAS . '.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        return $entity instanceof WatchAlertEntity ? $entity : null;
    }

    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.createdAt', 'DESC');
        });
    }

    public function filterByRun(WatchRunEntity $run): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($run): void {
            $qb->join(self::ALIAS . '.signal', 'deliverySignal')
                ->andWhere('deliverySignal.run = :run')
                ->setParameter('run', $run->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.createdAt', 'ASC');
        });
    }

    public function pendingDelivery(int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status IN (:statuses)')
            ->setParameter('statuses', [
                WatchDeliveryStatus::PENDING->value,
                WatchDeliveryStatus::DELIVERING->value,
                WatchDeliveryStatus::FAILED->value,
            ])
            ->orderBy(self::ALIAS . '.createdAt', 'ASC')
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery();

        foreach ($query->toIterable() as $alert) {
            if ($alert instanceof WatchAlertEntity) {
                yield $alert;
            }
        }
    }
}
