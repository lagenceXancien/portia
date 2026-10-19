<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface RagDocumentAccessPolicyInterface
{
    public function canRead(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
    ): bool;

    public function canIngest(
        UserEntity $user,
        WorkspaceEntity $workspace,
        SharePointDocumentProvenanceEntity $provenance,
    ): bool;
}
