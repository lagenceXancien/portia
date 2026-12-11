<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Authorizes AI context before any title, identifier or content is read.
 *
 * Context tools run below the HTTP access-control layer, so they must repeat
 * the decision at call time. This also makes a revoked grant effective for an
 * already-created side discussion.
 */
final class AiContextAccessService
{
    private bool $enforceAccess;

    public function __construct(
        private LibraryItemReadPolicy $libraryItems,
        private ?AccessDecisionService $access = null,
        ?bool $enforceAccess = null,
    ) {
        // Same rule as AccessPolicyMode::current(): only an explicit « shadow » ignores sharing.
        $this->enforceAccess = $enforceAccess
            ?? strtolower(trim((string) env('ACCESS_POLICY_MODE', 'enforce'))) !== 'shadow';
    }

    public function canReadConversation(
        UserEntity $user,
        WorkspaceEntity $workspace,
        ConversationEntity $conversation,
    ): bool {
        return $this->canReadLibraryItem($user, $workspace, $conversation);
    }

    public function canReadLibraryItem(
        UserEntity $user,
        WorkspaceEntity $workspace,
        AbstractLibraryItemEntity $item,
    ): bool {
        if (
            !$workspace->hasUser($user)
            || !$this->belongsToWorkspace($item->getWorkspace(), $workspace)
        ) {
            return false;
        }

        return $this->libraryItems->isGranted($user, $item, $workspace);
    }

    public function canReadWorkFolder(
        UserEntity $user,
        WorkspaceEntity $workspace,
        WorkFolderEntity $folder,
    ): bool {
        return $this->decides($user, $workspace, $folder, ResourceType::WORK_FOLDER);
    }

    /**
     * A document read through its folder (11/12): unlike canReadLibraryItem, the access the folder gives counts,
     * so a page a colleague wrote in the project is read by whoever may read the project, as the Agents do.
     */
    public function canReadFolderDocument(
        UserEntity $user,
        WorkspaceEntity $workspace,
        AbstractLibraryItemEntity $item,
    ): bool {
        return $this->decides($user, $workspace, $item, ResourceType::LIBRARY_ITEM);
    }

    private function decides(
        UserEntity $user,
        WorkspaceEntity $workspace,
        WorkFolderEntity|AbstractLibraryItemEntity $resource,
        ResourceType $type,
    ): bool {
        if (
            !$workspace->hasUser($user)
            || !$this->belongsToWorkspace($resource->getWorkspace(), $workspace)
        ) {
            return false;
        }

        // AI context can contain the complete project knowledge pack. When
        // the decision engine exists, its READ decision is authoritative even
        // while regular UI routes still compare policies in shadow mode.
        if ($this->access !== null) {
            return $this->access->isGranted(AccessCapability::READ, $user, $resource, $type);
        }

        if ($this->enforceAccess) {
            // Context is sensitive: an unavailable policy engine must never
            // silently broaden access while enforcement is enabled.
            return false;
        }

        return true;
    }

    private function belongsToWorkspace(
        WorkspaceEntity $resourceWorkspace,
        WorkspaceEntity $activeWorkspace,
    ): bool {
        return $resourceWorkspace->getId()->equals($activeWorkspace->getId());
    }
}
