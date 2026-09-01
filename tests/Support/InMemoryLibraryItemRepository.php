<?php

declare(strict_types=1);

namespace Tests\Support;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use DateTimeInterface;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class InMemoryLibraryItemRepository implements LibraryItemRepositoryInterface
{
    /** @var array<string,AbstractLibraryItemEntity> */
    private array $items = [];

    public function add(AbstractLibraryItemEntity $item): self
    {
        $this->items[(string) $item->getId()->getValue()] = $item;

        return $this;
    }

    public function remove(AbstractLibraryItemEntity $item): self
    {
        unset($this->items[(string) $item->getId()->getValue()]);

        return $this;
    }

    public function ofId(Id $id): AbstractLibraryItemEntity
    {
        $key = (string) $id->getValue();
        if (!isset($this->items[$key])) {
            throw new LibraryItemNotFoundException($id);
        }

        return $this->items[$key];
    }

    public function ofExternalId(ExternalId $externalId): AbstractLibraryItemEntity
    {
        foreach ($this->items as $item) {
            if ((string) $item->getExternalId()->value === (string) $externalId->value) {
                return $item;
            }
        }

        throw new LibraryItemNotFoundException($externalId);
    }

    public function filterByUser(Id|UserEntity $user, Visibility|Id|WorkspaceEntity $visibility = Visibility::PRIVATE): static
    {
        return $this;
    }

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        return $this;
    }

    public function filterByState(State ...$states): static
    {
        return $this;
    }

    public function filterByType(ItemType $type): static
    {
        return $this;
    }

    public function filterByModel(Model $model): static
    {
        return $this;
    }

    public function excludeMetaKey(string $key): static
    {
        return $this;
    }

    public function createdAfter(DateTimeInterface $date): static
    {
        return $this;
    }

    public function createdBefore(DateTimeInterface $date): static
    {
        return $this;
    }

    public function search(string $terms): static
    {
        return $this;
    }

    public function excludeTemporary(): static
    {
        $this->items = array_filter(
            $this->items,
            static fn(AbstractLibraryItemEntity $item): bool => !$item->isTemporary()
        );

        return $this;
    }

    public function sort(SortDirection $dir, ?SortParameter $sortParameter = null): static
    {
        return $this;
    }

    public function startingAfter(AbstractLibraryItemEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function endingBefore(AbstractLibraryItemEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator(array_values($this->items));
    }

    public function slice(int $start, int $size = 20): self
    {
        return $this;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}
