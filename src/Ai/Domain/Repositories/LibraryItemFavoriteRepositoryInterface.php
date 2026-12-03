<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use User\Domain\Entities\UserEntity;

interface LibraryItemFavoriteRepositoryInterface
{
    /**
     * Writes the star now, not at the next flush.
     *
     * @return bool False when the member already starred this item (two requests at once): nothing is written.
     */
    public function add(LibraryItemFavoriteEntity $favorite): bool;

    public function remove(LibraryItemFavoriteEntity $favorite): void;

    public function ofUserAndItem(UserEntity $user, AbstractLibraryItemEntity $item): ?LibraryItemFavoriteEntity;

    /**
     * Which of these items the member starred, in one query.
     *
     * @param list<string> $itemIds Item ids, as strings.
     * @return list<string> The starred ones, as strings.
     */
    public function starredAmong(UserEntity $user, array $itemIds): array;
}
