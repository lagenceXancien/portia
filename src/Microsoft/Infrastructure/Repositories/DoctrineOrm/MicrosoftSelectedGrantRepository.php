<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;

final class MicrosoftSelectedGrantRepository implements MicrosoftSelectedGrantRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(MicrosoftSelectedGrantEntity $grant): void
    {
        $this->entityManager->persist($grant);
    }

    public function findForWorkspaceAndId(Id $workspaceId, Id $grantId): ?MicrosoftSelectedGrantEntity
    {
        return $this->entityManager->getRepository(MicrosoftSelectedGrantEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'id.value' => $grantId,
        ]);
    }

    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
    {
        return $this->entityManager->getRepository(MicrosoftSelectedGrantEntity::class)->findBy([
            'workspace' => $workspaceId,
            'connection' => $connectionId,
        ]);
    }

    public function findForWorkspaceConnectionSiteAndMode(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        string $siteId,
        GraphAccessMode $mode,
    ): ?MicrosoftSelectedGrantEntity {
        return $this->entityManager->getRepository(MicrosoftSelectedGrantEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'connection' => $connection,
            'siteId' => $siteId,
            'mode' => $mode,
        ]);
    }
}
