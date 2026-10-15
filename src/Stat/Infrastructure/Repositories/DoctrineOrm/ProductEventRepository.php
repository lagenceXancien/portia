<?php

declare(strict_types=1);

namespace Stat\Infrastructure\Repositories\DoctrineOrm;

use ArrayIterator;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Stat\Domain\Entities\ProductEventEntity;
use Stat\Domain\Repositories\ProductEventRepositoryInterface;
use Stat\Domain\ValueObjects\ProductEventName;
use Traversable;

class ProductEventRepository implements ProductEventRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Override]
    public function track(
        ProductEventName $name,
        string $module,
        string $attribute,
        DateTimeImmutable $day,
        int $count = 1,
    ): void {
        $existing = $this->entityManager
            ->getRepository(ProductEventEntity::class)
            ->findOneBy([
                'date' => $day,
                'name' => $name,
                'module' => $module,
                'attribute' => $attribute,
            ]);

        if ($existing instanceof ProductEventEntity) {
            $existing->increment($count);
            return;
        }

        $this->entityManager->persist(new ProductEventEntity(
            $name,
            $module,
            $attribute,
            $day,
            $count,
        ));
    }

    #[Override]
    public function findBetween(
        DateTimeInterface $start,
        DateTimeInterface $end,
    ): Traversable {
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'e.date AS date',
                'e.name AS name',
                'e.module AS module',
                'e.attribute AS attribute',
                'SUM(e.metric) AS tally',
            )
            ->from(ProductEventEntity::class, 'e')
            ->where('e.date >= :start')
            ->andWhere('e.date <= :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->groupBy('e.date', 'e.name', 'e.module', 'e.attribute')
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.name', 'ASC')
            ->getQuery()
            ->getResult();

        $dataset = [];
        foreach ($rows as $row) {
            $name = $row['name'];

            $dataset[] = [
                'date' => $row['date'] instanceof DateTimeInterface
                    ? $row['date']->format('Y-m-d')
                    : (string) $row['date'],
                'name' => $name instanceof ProductEventName ? $name->value : (string) $name,
                'module' => (string) $row['module'],
                'attribute' => (string) $row['attribute'],
                'count' => (int) $row['tally'],
            ];
        }

        return new ArrayIterator($dataset);
    }
}
