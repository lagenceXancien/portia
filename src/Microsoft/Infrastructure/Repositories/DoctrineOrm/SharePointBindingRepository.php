<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class SharePointBindingRepository implements SharePointBindingRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointBindingEntity $binding): void
    {
        $this->em->persist($binding);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointBindingEntity
    {
        return $this->em->getRepository(SharePointBindingEntity::class)->findOneBy(['workspace' => $workspaceId, 'id.value' => $id]);
    }
    public function findForWorkspaceWorkFolder(Id $workspaceId, WorkFolderEntity $folder): ?SharePointBindingEntity
    {
        return $this->em->getRepository(SharePointBindingEntity::class)->findOneBy(['workspace' => $workspaceId, 'workFolder' => $folder]);
    }
    public function listForWorkspaceSite(Id $workspaceId, Id $siteId): array
    {
        return $this->em->getRepository(SharePointBindingEntity::class)->findBy(['workspace' => $workspaceId, 'site' => $siteId]);
    }
}
