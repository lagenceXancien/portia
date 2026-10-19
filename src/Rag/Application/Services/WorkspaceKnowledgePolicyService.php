<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WorkspaceKnowledgePolicyService
{
    public function __construct(private OpaqueRagReferenceService $references)
    {
    }

    public function workspaceReason(WorkspaceEntity $workspace): ?string
    {
        if ($workspace->isPersonal()) {
            return 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE';
        }

        if (!$this->references->globallyEnabled()) {
            return 'KNOWLEDGE_DISABLED';
        }

        $subscription = $workspace->getSubscription();
        if (
            $subscription === null
            || !($subscription->getPlan()->getConfig()->tools['search_workspace_knowledge'] ?? false)
        ) {
            return 'WORKSPACE_KNOWLEDGE_NOT_INCLUDED';
        }

        return null;
    }

    public function canUse(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        return $workspace->hasUser($user) && $this->workspaceReason($workspace) === null;
    }

    public function canConfigure(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        return $workspace->getOwner()->getId()->equals($user->getId())
            && $this->workspaceReason($workspace) === null;
    }
}
