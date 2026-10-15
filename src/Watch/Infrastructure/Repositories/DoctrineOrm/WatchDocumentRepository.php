<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchDocumentEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;

final class WatchDocumentRepository extends AbstractRepository implements WatchDocumentRepositoryInterface
{
    private const ALIAS = 'watchDocument';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchDocumentEntity::class, self::ALIAS);
    }

    public function add(WatchDocumentEntity $document): static
    {
        $this->em->persist($document);
        return $this;
    }

    public function latestByUrl(WatchEntity $watch, string $url): ?WatchDocumentEntity
    {
        $entity = $this->em->getRepository(WatchDocumentEntity::class)->findOneBy([
            'watch' => $watch,
            'canonicalUrlHash' => hash('sha256', trim($url)),
        ], ['collectedAt' => 'DESC']);
        return $entity instanceof WatchDocumentEntity ? $entity : null;
    }

    /** Sources behind a watch, freshest first, for the reader's source strip. */
    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
                ->orderBy(self::ALIAS . '.collectedAt', 'DESC');
        });
    }

    public function findVersion(WatchEntity $watch, string $url, string $contentHash): ?WatchDocumentEntity
    {
        $entity = $this->em->getRepository(WatchDocumentEntity::class)->findOneBy([
            'watch' => $watch,
            'canonicalUrlHash' => hash('sha256', trim($url)),
            'contentHash' => $contentHash,
        ]);
        return $entity instanceof WatchDocumentEntity ? $entity : null;
    }

    public function evidenceExpiredBefore(DateTimeInterface $before, int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.evidenceKey IS NOT NULL')
            ->andWhere(self::ALIAS . '.rawExpiresAt <= :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery();

        foreach ($query->toIterable() as $document) {
            if ($document instanceof WatchDocumentEntity) {
                yield $document;
            }
        }
    }

    public function withEvidence(int $limit = 100): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.evidenceKey IS NOT NULL')
            ->orderBy(self::ALIAS . '.collectedAt', 'ASC')
            ->setMaxResults(max(1, min($limit, 5000)))
            ->getQuery();

        foreach ($query->toIterable() as $document) {
            if ($document instanceof WatchDocumentEntity) {
                yield $document;
            }
        }
    }

    public function purgeMetadataExpiredBefore(DateTimeInterface $before, int $limit = 100): int
    {
        $ids = $this->em->createQueryBuilder()
            ->select('expired.identifier.value')
            ->from(WatchDocumentEntity::class, 'expired')
            ->andWhere('expired.metadataExpiresAt <= :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->setMaxResults(max(1, min($limit, 1000)))
            ->getQuery()
            ->getSingleColumnResult();

        if ($ids === []) {
            return 0;
        }

        return $this->em->createQueryBuilder()
            ->delete(WatchDocumentEntity::class, 'purge')
            ->andWhere('purge.identifier.value IN (:ids)')
            ->setParameter('ids', $ids, \Doctrine\DBAL\ArrayParameterType::BINARY)
            ->getQuery()
            ->execute();
    }
}
