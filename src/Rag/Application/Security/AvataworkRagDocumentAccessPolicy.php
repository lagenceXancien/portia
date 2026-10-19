<?php

declare(strict_types=1);

namespace Rag\Application\Security;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Rag\Application\Contracts\RagDocumentAccessPolicyInterface;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class AvataworkRagDocumentAccessPolicy implements RagDocumentAccessPolicyInterface
{
    public function __construct(
        private AccessDecisionService $access,
        private SharePointEffectiveAccessService $sharePointAccess,
    )
    {
    }

    public function canRead(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
    ): bool {
        if (
            !$document->getWorkspace()->getId()->equals($workspace->getId())
            || !$document->getBinding()->getWorkspace()->getId()->equals($workspace->getId())
            || !$document->getBinding()->getSite()->isActive()
            || !$document->getBinding()->getSite()->getConnection()->isActive()
            || $document->getBinding()->getDrive()->getState() !== SharePointResourceState::ACTIVE
            || $document->getBinding()->getState() !== SharePointResourceState::ACTIVE
            || $document->getProvenance()->getState() !== SharePointProvenanceState::CURRENT
        ) {
            return false;
        }

        // SharePoint is the sole documentary authority. A Dossier grant only
        // narrows the search scope and can never grant document access.
        return $this->sharePointAccess->verify($user, $workspace, $document);
    }

    public function canIngest(
        UserEntity $user,
        WorkspaceEntity $workspace,
        SharePointDocumentProvenanceEntity $provenance,
    ): bool {
        if (
            !$provenance->getWorkspace()->getId()->equals($workspace->getId())
            || $provenance->getState() !== SharePointProvenanceState::CURRENT
        ) {
            return false;
        }

        return $this->access->isGranted(
            AccessCapability::EDIT,
            $user,
            $provenance->getWorkFolder(),
        );
    }
}
