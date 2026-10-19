<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Shared\Domain\ValueObjects\Id;

interface RagRemoteDocumentRepositoryInterface
{
    public function add(RagRemoteDocumentEntity $document): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?RagRemoteDocumentEntity;
    public function findForWorkspaceItem(Id $workspaceId, Id $bindingId, string $itemId): ?RagRemoteDocumentEntity;
    public function findForProvenance(Id $workspaceId, Id $provenanceId): ?RagRemoteDocumentEntity;
    /** @return list<RagRemoteDocumentEntity> */
    public function listForWorkspace(Id $workspaceId, int $limit = 500): array;
    /** @return list<RagRemoteDocumentEntity> */
    public function findReadyForWorkspace(Id $workspaceId, int $limit = 1000): array;
    /** @return list<RagRemoteDocumentEntity> */
    public function findForWorkspaceAndProviderFiles(Id $workspaceId, array $providerFileIds): array;
    /** @return list<RagRemoteDocumentEntity> */
    public function listForBinding(Id $workspaceId, Id $bindingId, int $limit = 2000): array;

    /**
     * Documents still held by the provider although their SharePoint binding
     * was revoked or deleted (source removed, site disconnected, folder unbound).
     *
     * @return list<RagRemoteDocumentEntity>
     */
    public function listHeldForWithdrawnBindings(int $limit = 50): array;
}
