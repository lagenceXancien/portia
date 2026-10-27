<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use DateTimeImmutable;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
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

    public function listActiveForWorkspace(Id $workspaceId): array
    {
        return $this->em->getRepository(SharePointBindingEntity::class)->findBy(
            ['workspace' => $workspaceId, 'state' => SharePointResourceState::ACTIVE],
        );
    }

    public function listActive(int $limit): array
    {
        return $this->em->getRepository(SharePointBindingEntity::class)->findBy(
            ['state' => SharePointResourceState::ACTIVE],
            ['lastAccessAt' => 'DESC', 'createdAt' => 'ASC'],
            max(1, $limit),
        );
    }

    public function listToFollow(DateTimeImmutable $notFollowedSince, int $limit): array
    {
        return $this->em->createQueryBuilder()
            ->select('b')
            ->from(SharePointBindingEntity::class, 'b')
            ->where('b.state = :state')
            ->andWhere('b.lastFollowedAt IS NULL OR b.lastFollowedAt < :since')
            ->setParameter('state', SharePointResourceState::ACTIVE)
            ->setParameter('since', $notFollowedSince)
            ->orderBy('b.lastFollowedAt', 'ASC')
            ->addOrderBy('b.createdAt', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();
    }

    public function findActiveForDriveItem(
        SharePointDriveSelectionEntity $drive,
        string $itemId,
    ): ?SharePointBindingEntity {
        return $this->em->getRepository(SharePointBindingEntity::class)->findOneBy([
            'drive' => $drive,
            'folderItemId' => $itemId,
            'state' => SharePointResourceState::ACTIVE,
        ]);
    }
}
