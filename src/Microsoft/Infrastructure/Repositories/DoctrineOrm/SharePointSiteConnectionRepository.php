<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class SharePointSiteConnectionRepository implements SharePointSiteConnectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointSiteConnectionEntity $site): void
    {
        $this->em->persist($site);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointSiteConnectionEntity
    {
        return $this->em->getRepository(SharePointSiteConnectionEntity::class)->findOneBy(['workspace' => $workspaceId, 'id.value' => $id]);
    }
    public function findForWorkspaceConnectionAndSite(Id $workspaceId, MicrosoftTenantConnectionEntity $connection, string $siteId): ?SharePointSiteConnectionEntity
    {
        return $this->em->getRepository(SharePointSiteConnectionEntity::class)->findOneBy(['workspace' => $workspaceId, 'connection' => $connection, 'siteId' => $siteId]);
    }
    public function listForWorkspaceConnection(Id $workspaceId, MicrosoftTenantConnectionEntity $connection): array
    {
        return $this->em->getRepository(SharePointSiteConnectionEntity::class)->findBy([
            'workspace' => $workspaceId,
            'connection' => $connection,
        ], ['updatedAt' => 'DESC']);
    }
}
