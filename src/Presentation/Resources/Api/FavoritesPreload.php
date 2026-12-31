<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Application\Services\LibraryItemFavorites;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Presentation\Security\AccessSerializationContext;

/**
 * Reads the viewer's stars for a page of items in one query, before the page
 * is serialized, so `is_favorite` in ImageResource and VideoResource costs
 * nothing per item (#451).
 */
final class FavoritesPreload
{
    /**
     * @param iterable<mixed> $items
     * @return array<mixed> The same items, as an array (an Iterator is read once).
     *
     * @SuppressWarnings(PHPMD.StaticAccess) a JSON resource has no constructor injection
     */
    public static function page(iterable $items): array
    {
        $page = is_array($items) ? $items : iterator_to_array($items, false);

        $viewer = AccessSerializationContext::viewer();
        if ($viewer === null) {
            return $page;
        }

        $media = array_values(array_filter(
            $page,
            static fn(mixed $item): bool => $item instanceof ImageEntity || $item instanceof VideoEntity
        ));
        if ($media === []) {
            return $page;
        }

        try {
            /** @var LibraryItemFavorites $favorites */
            $favorites = \Application::make(LibraryItemFavorites::class);
            $favorites->preload($viewer, $media);
        } catch (\Throwable) {
            // The resources then ask one by one, or say false.
        }

        return $page;
    }
}
