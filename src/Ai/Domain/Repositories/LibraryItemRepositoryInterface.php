<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\PrivateSessionId;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface LibraryItemRepositoryInterface extends RepositoryInterface
{
    /**
     * @param AbstractLibraryItemEntity $item
     * @return LibraryItemRepositoryInterface
     */
    public function add(AbstractLibraryItemEntity $item): self;

    /**
     * @param AbstractLibraryItemEntity $item
     * @return LibraryItemRepositoryInterface
     */
    public function remove(AbstractLibraryItemEntity $item): self;

    /**
     * @param Id $id
     * @return AbstractLibraryItemEntity
     * @throws LibraryItemNotFoundException
     */
    public function ofId(Id $id): AbstractLibraryItemEntity;

    /**
     * @param ExternalId $externalId
     * @return AbstractLibraryItemEntity
     * @throws LibraryItemNotFoundException
     */
    public function ofExternalId(ExternalId $externalId): AbstractLibraryItemEntity;

    /**
     * @param Id|UserEntity $user
     * @param Visibility|Id|WorkspaceEntity $visibility
     * @return static
     */
    public function filterByUser(
        Id|UserEntity $user,
        Visibility|Id|WorkspaceEntity $visibility = Visibility::PRIVATE
    ): static;

    /**
     * @param Id|WorkspaceEntity $workspace
     * @return static
     */
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    /** Les créations publiées, tous espaces confondus. */
    public function filterPublic(): static;

    /** @param Id|array<Id> $ids */
    public function filterById(Id|array $ids): static;

    /**
     * @param State ...$states
     * @return static
     */
    /**
     * Items published to the community feed.
     *
     * A filter of its own rather than a visibility filter: PUBLIC says the
     * item can be reached, this says it asked to be listed.
     */
    public function filterByCommunity(): static;

    /** Items the user pinned. */
    public function filterByPinned(): static;

    /** Items this member starred (#451) in this workspace: their own stars, never anyone else's. */
    public function filterByFavoriteOf(Id|UserEntity $user, Id|WorkspaceEntity $workspace): static;

    public function filterByState(State ...$states): static;

    /**
     * @param ItemType $type
     * @return static
     */
    public function filterByType(ItemType $type): static;

    /**
     * @param Model $model
     * @return static
     */
    public function filterByModel(Model $model): static;

    /**
     * @param string $key
     * @return static
     */
    public function excludeMetaKey(string $key): static;

    /** Keeps only the items whose meta carries this key, whatever its value (t27: the films of a montage). */
    public function withMetaKey(string $key): static;

    /** The items in the trash only (e22): before any other filter. */
    public function filterTrashed(): static;

    /**
     * Keeps only the items whose meta carries this exact key/value pair.
     *
     * @param string $key
     * @param string $value
     * @return static
     */
    public function filterByMetaValue(string $key, string $value): static;

    /**
     * Narrows to the items whose request params may carry this value (a
     * Studio batch's mark). The JSON column is matched as text, so the store
     * can keep a few more: a caller that needs the exact key and value
     * compares them on the entities it gets.
     */
    public function filterByRequestParam(string $key, string $value): static;

    /**
     * @param DateTimeInterface $date
     * @return static
     */
    public function createdAfter(DateTimeInterface $date): static;

    /**
     * @param DateTimeInterface $date
     * @return static
     */
    public function createdBefore(DateTimeInterface $date): static;

    /**
     * @param string $terms
     * @return static
     */
    public function search(string $terms): static;

    /**
     * Cherche dans le contenu d'un souvenir, et non dans son titre : un
     * souvenir n'en a jamais, ce qui rendait search() inoperante pour ce type.
     *
     * La methode se cadre elle-meme sur MemoryEntity, car `content` n'est pas
     * mappe sur la racine abstraite. Ne pas l'utiliser pour un autre type.
     *
     * @param string $terms
     * @return static
     */
    public function searchMemoryContent(string $terms): static;

    /**
     * Retrouve un souvenir par l'empreinte de son contenu normalise, pour
     * rejeter un doublon exact sans comparer quoi que ce soit. Se cadre
     * elle-meme sur MemoryEntity, comme searchMemoryContent().
     *
     * @param string $hash
     * @return static
     */
    public function filterByMemoryHash(string $hash): static;

    /**
     * Excludes temporary items from the results.
     * @return static
     */
    public function excludeTemporary(): static;

    /**
     * Only what counts as a creation (« Projets », 18/11): no note, no conversation without a message (the one the
     * Editor opens beside a text). « N créations sans projet » and the picker list the same.
     */
    public function onlyCreations(): static;

    /**
     * Keeps only the items created in the given private-mode session. A
     * session with no value matches nothing.
     *
     * @param PrivateSessionId $session
     * @return static
     */
    public function filterByPrivateSession(PrivateSessionId $session): static;

    /**
     * @param SortDirection $dir
     * @param null|SortParameter $sortParameter
     * @return static
     */
    public function sort(
        SortDirection $dir,
        ?SortParameter $sortParameter = null
    ): static;

    /**
     * @param AbstractLibraryItemEntity $cursor
     * @return Iterator<AbstractLibraryItemEntity>
     */
    public function startingAfter(AbstractLibraryItemEntity $cursor): Iterator;

    /**
     * @param AbstractLibraryItemEntity $cursor
     * @return Iterator<AbstractLibraryItemEntity>
     */
    public function endingBefore(AbstractLibraryItemEntity $cursor): Iterator;
}
