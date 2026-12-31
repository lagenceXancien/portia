<?php

declare(strict_types=1);

namespace Presentation\Resources\Api\Traits;

use Ai\Application\Services\LibraryItemFavorites;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Presentation\Security\AccessSerializationContext;

/**
 * `is_favorite` of a library item for the member the request is made as (#451).
 *
 * Personal: another member's star is never read here. Without a viewer (a cron
 * or a worker serializing) nobody starred anything. The list handler preloads
 * the page's stars, so a list is one query, not one per item.
 */
trait SerializesFavorite
{
    /** @SuppressWarnings(PHPMD.StaticAccess) a JSON resource has no constructor injection */
    private function isFavoriteForViewer(AbstractLibraryItemEntity $item): bool
    {
        $viewer = AccessSerializationContext::viewer();
        if ($viewer === null) {
            return false;
        }

        try {
            /** @var LibraryItemFavorites $favorites */
            $favorites = \Application::make(LibraryItemFavorites::class);

            return $favorites->isFavorite($viewer, $item);
        } catch (\Throwable) {
            return false;
        }
    }
}
