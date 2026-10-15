<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Rag\Domain\Entities\RagUsageMetricEntity;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final readonly class RagUsageMetricRepository implements RagUsageMetricRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(RagUsageMetricEntity $metric): void
    {
        $this->em->persist($metric);
    }
    public function sumForWorkspace(Id $workspaceId, DateTimeImmutable $since, string $unit): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(metric.quantity), 0)')
            ->from(RagUsageMetricEntity::class, 'metric')
            ->where('metric.workspace = :workspace')
            ->andWhere('metric.recordedAt >= :since')
            ->andWhere('metric.unit = :unit')
            ->setParameter('workspace', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter('since', $since)
            ->setParameter('unit', $unit)
            ->getQuery()->getSingleScalarResult();
    }
    public function sumAllSince(DateTimeImmutable $since, string $unit): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(metric.quantity), 0)')
            ->from(RagUsageMetricEntity::class, 'metric')
            ->where('metric.recordedAt >= :since')
            ->andWhere('metric.unit = :unit')
            ->setParameter('since', $since)
            ->setParameter('unit', $unit)
            ->getQuery()->getSingleScalarResult();
    }
}
