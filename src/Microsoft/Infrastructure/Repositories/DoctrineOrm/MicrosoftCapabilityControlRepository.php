<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Domain\Entities\MicrosoftCapabilityControlEntity;
use Microsoft\Domain\Repositories\MicrosoftCapabilityControlRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

final class MicrosoftCapabilityControlRepository implements MicrosoftCapabilityControlRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(MicrosoftCapabilityControlEntity $control): void
    {
        $this->entityManager->persist($control);
    }

    public function applicable(
        Id $workspaceId,
        MicrosoftTenantId $tenantId,
        Id $connectionId,
        GraphCapability $capability,
    ): array {
        $builder = $this->entityManager->createQueryBuilder();
        return $builder
            ->select('control')
            ->from(MicrosoftCapabilityControlEntity::class, 'control')
            ->leftJoin('control.connection', 'connection')
            ->where('control.workspace = :workspace')
            ->andWhere('control.tenantId = :tenant')
            ->andWhere('control.capability = :capability')
            ->andWhere('(connection IS NULL OR connection.id.value = :connection)')
            ->setParameter('workspace', $workspaceId)
            ->setParameter('tenant', $tenantId->value)
            ->setParameter('capability', $capability)
            ->setParameter('connection', $connectionId)
            ->getQuery()
            ->getResult();
    }
}
