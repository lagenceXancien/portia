<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchSourceState;

final class WatchSourceRepository extends AbstractRepository implements WatchSourceRepositoryInterface
{
    private const ALIAS = 'watchSource';

    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchSourceEntity::class, self::ALIAS);
    }

    public function add(WatchSourceEntity $source): static
    {
        $this->em->persist($source);
        return $this;
    }

    public function findByValue(WatchEntity $watch, string $value): ?WatchSourceEntity
    {
        $entity = $this->em->getRepository(WatchSourceEntity::class)->findOneBy([
            'watch' => $watch,
            'canonicalKey' => hash('sha256', trim($value)),
        ]);
        return $entity instanceof WatchSourceEntity ? $entity : null;
    }

    public function filterByWatch(WatchEntity $watch): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($watch): void {
            $qb->andWhere(self::ALIAS . '.watch = :watch')
                ->setParameter(
                    'watch',
                    $watch->getId()->getValue()->getBytes(),
                    Types::BINARY,
                );
        });
    }

    public function countActiveCollectableSourcesByWatch(WatchEntity $watch): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(source.identifier.value)')
            ->from(WatchSourceEntity::class, 'source')
            ->andWhere('source.watch = :watch')
            ->andWhere('source.state = :state')
            ->andWhere('source.kind != :queryKind')
            ->setParameter('watch', $watch->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('state', WatchSourceState::ACTIVE->value, Types::STRING)
            ->setParameter('queryKind', WatchSourceKind::QUERY->value, Types::STRING)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
