<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use Ai\Domain\Repositories\LibraryItemFavoriteRepositoryInterface;
use User\Domain\Entities\UserEntity;

/**
 * A member's personal stars on library items (#451).
 *
 * Starring is idempotent, unstarring what is not starred is not an error. It
 * says nothing about who may star what: the caller checks that the member can
 * read the item, in their current workspace, before asking.
 *
 * Serializing a list asks "is it starred?" once per item, so preload() answers
 * for a whole page in one query and the resources read it from here. What was
 * answered is remembered per member for the life of the request.
 */
class LibraryItemFavorites
{
    /** @var array<string,array<string,bool>> member id => item id => starred */
    private array $known = [];

    public function __construct(private LibraryItemFavoriteRepositoryInterface $repository)
    {
    }

    /** @return bool Whether the star was added now (false: it was already there). */
    public function star(UserEntity $user, AbstractLibraryItemEntity $item): bool
    {
        if (
            ($this->known[(string) $user->getId()][(string) $item->getId()] ?? false)
            || $this->repository->ofUserAndItem($user, $item) !== null
        ) {
            $this->remember($user, $item, true);
            return false;
        }

        $added = $this->repository->add(new LibraryItemFavoriteEntity($user, $item));
        $this->remember($user, $item, true);

        return $added;
    }

    /** @return bool Whether a star was removed now (false: there was none). */
    public function unstar(UserEntity $user, AbstractLibraryItemEntity $item): bool
    {
        $favorite = $this->repository->ofUserAndItem($user, $item);
        $this->remember($user, $item, false);

        if ($favorite === null) {
            return false;
        }

        $this->repository->remove($favorite);

        return true;
    }

    public function isFavorite(UserEntity $user, AbstractLibraryItemEntity $item): bool
    {
        $known = $this->known[(string) $user->getId()][(string) $item->getId()] ?? null;
        if ($known !== null) {
            return $known;
        }

        $this->preload($user, [$item]);

        return $this->known[(string) $user->getId()][(string) $item->getId()] ?? false;
    }

    /**
     * Answers for all these items with one query.
     *
     * @param iterable<AbstractLibraryItemEntity> $items
     */
    public function preload(UserEntity $user, iterable $items): void
    {
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (string) $item->getId();
        }
        if ($ids === []) {
            return;
        }

        $starred = array_flip($this->repository->starredAmong($user, $ids));
        foreach ($ids as $id) {
            $this->known[(string) $user->getId()][$id] = isset($starred[$id]);
        }
    }

    private function remember(UserEntity $user, AbstractLibraryItemEntity $item, bool $starred): void
    {
        $this->known[(string) $user->getId()][(string) $item->getId()] = $starred;
    }
}
