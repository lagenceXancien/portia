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
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

final class WatchSignalRepository extends AbstractRepository implements WatchSignalRepositoryInterface
{
    private const ALIAS = 'watchSignal';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchSignalEntity::class, self::ALIAS);
    }

    public function add(WatchSignalEntity $signal): static
    {
        $this->em->persist($signal);
        return $this;
    }

    public function find(Id $identifier): ?WatchSignalEntity
    {
        $entity = $this->em->find(WatchSignalEntity::class, $identifier);
        return $entity instanceof WatchSignalEntity ? $entity : null;
    }

    public function findByRunSemantic(WatchRunEntity $run, string $semanticKey): ?WatchSignalEntity
    {
        $entity = $this->em->getRepository(WatchSignalEntity::class)->findOneBy([
            'run' => $run,
            'semanticKey' => $semanticKey,
        ]);
        return $entity instanceof WatchSignalEntity ? $entity : null;
    }

    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filterWatch($watch);
    }

    public function filterByRun(WatchRunEntity $run): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($run): void {
            $qb->andWhere(self::ALIAS . '.run = :run')
                ->setParameter('run', $run->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.createdAt', 'DESC');
        });
    }

    /**
     * Signals worth reading that appeared after the reader last caught up.
     * Discarded ones never count: they are noise the engine already filtered.
     */
    public function countUnseen(WatchEntity $watch, ?DateTimeInterface $since): int
    {
        $query = $this->em->createQueryBuilder()
            ->select('COUNT(' . self::ALIAS . '.identifier.value)')
            ->from(WatchSignalEntity::class, self::ALIAS)
            ->andWhere(self::ALIAS . '.watch = :watch')
            ->andWhere(self::ALIAS . '.disposition IN (:kept)')
            ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('kept', [
                WatchSignalDisposition::DIGEST->value,
                WatchSignalDisposition::IMMEDIATE->value,
            ]);

        if ($since !== null) {
            $query
                ->andWhere(self::ALIAS . '.createdAt > :since')
                ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    public function filterReviewQueue(WatchEntity $watch): static
    {
        return $this->filterWatch($watch)->filter(static function (QueryBuilder $qb): void {
            $qb->andWhere(self::ALIAS . '.disposition = :disposition')
                ->setParameter('disposition', WatchSignalDisposition::REVIEW->value, Types::STRING);
        });
    }

    public function forDigest(WatchEntity $watch, DateTimeInterface $start, DateTimeInterface $end): Iterator
    {
        $query = $this->em->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(WatchSignalEntity::class, self::ALIAS)
            ->andWhere(self::ALIAS . '.watch = :watch')
            ->andWhere(self::ALIAS . '.disposition = :disposition')
            ->andWhere(self::ALIAS . '.createdAt > :start')
            ->andWhere(self::ALIAS . '.createdAt <= :end')
            ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('disposition', WatchSignalDisposition::DIGEST->value, Types::STRING)
            ->setParameter('start', $start, Types::DATETIME_IMMUTABLE)
            ->setParameter('end', $end, Types::DATETIME_IMMUTABLE)
            ->orderBy(self::ALIAS . '.confidence', 'DESC')
            ->addOrderBy(self::ALIAS . '.createdAt', 'ASC')
            ->getQuery();

        foreach ($query->toIterable() as $signal) {
            if ($signal instanceof WatchSignalEntity) {
                yield $signal;
            }
        }
    }

    private function filterWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.createdAt', 'DESC');
        });
    }
}
