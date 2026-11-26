<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Visibility;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\ValueObjects\AdminPermission;

/**
 * Business-level read policy for existing library resources.
 *
 * Keeping this rule outside the HTTP layer lets command handlers reject a
 * forged command before billing, storage or an AI provider is invoked.
 */
final class LibraryItemReadPolicy
{
    /**
     * Set on a conversation once workspace knowledge returned passages into
     * it (AX Brain). Those passages were checked against the author's own
     * SharePoint rights only: sharing the conversation, by visibility, grant
     * or publication, would show them to people without that right (audit
     * 02/10, P1). Nobody but the author reads it, admins included.
     */
    public const AUTHOR_ONLY_META = 'workspace_knowledge';

    public static function authorOnly(UserEntity $user, AbstractLibraryItemEntity $item): ?bool
    {
        return $item->hasMeta(self::AUTHOR_ONLY_META)
            ? $item->getUser()->getId()->equals($user->getId())
            : null;
    }

    /** Whether this resource may never be shared (see AUTHOR_ONLY_META). */
    public static function keptByAuthor(object $resource): bool
    {
        return $resource instanceof AbstractLibraryItemEntity && $resource->hasMeta(self::AUTHOR_ONLY_META);
    }

    public function isGranted(
        UserEntity $user,
        AbstractLibraryItemEntity $item,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        if (($author = self::authorOnly($user, $item)) !== null) {
            return $author && $item->getWorkspace()->getId()->equals(($targetWorkspace ?? $user->getCurrentWorkspace())->getId());
        }

        if ($user->canAdmin(AdminPermission::CONTENT_BYPASS)) {
            return true;
        }

        if ($item->hasMeta('coach_runtime') || $item->hasMeta('agent_privacy_review')) {
            return false;
        }

        // Publié dans Explorer : lisible par tout compte connecté, c'est le
        // choix explicite de l'auteur ; il le retire quand il veut.
        if ($item->getVisibility() === Visibility::PUBLIC) {
            return true;
        }

        $workspace = $targetWorkspace ?? $user->getCurrentWorkspace();

        if (
            !$item->getWorkspace()->getId()->equals($workspace->getId())
            || !$workspace->hasUser($user)
        ) {
            return false;
        }

        if ($item->getUser()->getId()->equals($user->getId())) {
            return true;
        }

        // Preserve the existing library rule: non-owners may read resources
        // explicitly shared with their workspace. PUBLIC library items are not
        // broadened here; their public presentation is handled separately.
        return $item->getVisibility() === Visibility::WORKSPACE;
    }
}
