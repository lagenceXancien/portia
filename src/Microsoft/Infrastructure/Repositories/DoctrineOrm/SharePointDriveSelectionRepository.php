<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class SharePointDriveSelectionRepository implements SharePointDriveSelectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointDriveSelectionEntity $drive): void
    {
        $this->em->persist($drive);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointDriveSelectionEntity
    {
        return $this->em->getRepository(SharePointDriveSelectionEntity::class)->findOneBy(['workspace' => $workspaceId, 'id.value' => $id]);
    }
    public function findForWorkspaceSite(Id $workspaceId, SharePointSiteConnectionEntity $site): ?SharePointDriveSelectionEntity
    {
        return $this->em->getRepository(SharePointDriveSelectionEntity::class)->findOneBy(['workspace' => $workspaceId, 'site' => $site]);
    }
}
