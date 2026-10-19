<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class SharePointDocumentProvenanceRepository implements SharePointDocumentProvenanceRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointDocumentProvenanceEntity $provenance): void
    {
        $this->em->persist($provenance);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointDocumentProvenanceEntity
    {
        return $this->em->getRepository(SharePointDocumentProvenanceEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'id.value' => $id,
        ]);
    }
    public function latestForWorkspaceItem(Id $workspaceId, SharePointDriveSelectionEntity $drive, string $itemId): ?SharePointDocumentProvenanceEntity
    {
        return $this->em->getRepository(SharePointDocumentProvenanceEntity::class)->findOneBy(
            ['workspace' => $workspaceId, 'drive' => $drive, 'itemId' => $itemId],
            ['sourceVersion' => 'DESC'],
        );
    }
    public function findEquivalent(Id $workspaceId, SharePointDriveSelectionEntity $drive, string $itemId, ?string $etag): ?SharePointDocumentProvenanceEntity
    {
        return $this->em->getRepository(SharePointDocumentProvenanceEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'drive' => $drive,
            'itemId' => $itemId,
            'etag' => $etag,
        ]);
    }

    public function listCurrentForWorkspace(Id $workspaceId): array
    {
        return $this->em->getRepository(SharePointDocumentProvenanceEntity::class)->findBy(
            ['workspace' => $workspaceId],
            ['importedAt' => 'DESC'],
        );
    }
    public function listForBinding(Id $workspaceId, Id $bindingId): array
    {
        return $this->em->getRepository(SharePointDocumentProvenanceEntity::class)->findBy(
            ['workspace' => $workspaceId, 'binding' => $bindingId],
            ['sourceVersion' => 'DESC'],
        );
    }
}
