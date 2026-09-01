<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Visibility;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Business-level read policy for existing library resources.
 *
 * Keeping this rule outside the HTTP layer lets command handlers reject a
 * forged command before billing, storage or an AI provider is invoked.
 */
final class LibraryItemReadPolicy
{
    public function isGranted(
        UserEntity $user,
        AbstractLibraryItemEntity $item,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        if ($item->hasMeta('coach_runtime')) {
            return false;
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
