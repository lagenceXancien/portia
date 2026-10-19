<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\SharePointDocumentUserAccessEntity;
use Shared\Domain\ValueObjects\Id;

interface SharePointDocumentUserAccessRepositoryInterface
{
    public function add(SharePointDocumentUserAccessEntity $decision): void;
    public function find(Id $workspaceId, RagRemoteDocumentEntity $document, Id $userId): ?SharePointDocumentUserAccessEntity;
    /** @param list<RagRemoteDocumentEntity> $documents @return list<SharePointDocumentUserAccessEntity> */
    public function findForDocuments(Id $workspaceId, array $documents, Id $userId): array;
    public function deleteForUser(Id $workspaceId, Id $userId): void;
}
