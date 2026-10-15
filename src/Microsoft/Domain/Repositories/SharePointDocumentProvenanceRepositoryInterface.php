<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointDocumentProvenanceRepositoryInterface
{
    public function add(SharePointDocumentProvenanceEntity $provenance): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointDocumentProvenanceEntity;
    public function latestForWorkspaceItem(Id $workspaceId, SharePointDriveSelectionEntity $drive, string $itemId): ?SharePointDocumentProvenanceEntity;
    public function findEquivalent(Id $workspaceId, SharePointDriveSelectionEntity $drive, string $itemId, ?string $etag): ?SharePointDocumentProvenanceEntity;

    /** @return list<SharePointDocumentProvenanceEntity> */
    public function listCurrentForWorkspace(Id $workspaceId): array;
    /** @return list<SharePointDocumentProvenanceEntity> */
    public function listForBinding(Id $workspaceId, Id $bindingId): array;
}
