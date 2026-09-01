<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WorkFolderRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderEntity $folder): static;

    public function remove(WorkFolderEntity $folder): static;

    /**
     * @throws WorkFolderNotFoundException
     */
    public function ofId(Id $id): WorkFolderEntity;

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    public function filterByParent(WorkFolderEntity $parent): static;

    public function filterRoot(): static;

    public function filterUnfiled(): static;

    public function filterActionable(): static;

    public function filterByType(WorkFolderType $type): static;

    /**
     * @param array<WorkFolderType> $types
     */
    public function filterByTypes(array $types): static;

    public function filterByStatus(WorkFolderStatus $status): static;

    public function search(string $query): static;

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static;

    public function sortByCreated(SortDirection $dir): static;

    public function sortByUpdated(SortDirection $dir): static;

    public function sortByName(SortDirection $dir): static;

    public function startingAfter(WorkFolderEntity $cursor): Iterator;

    public function endingBefore(WorkFolderEntity $cursor): Iterator;

    /**
     * @return Iterator<WorkFolderEntity>
     */
    public function recentFirst(): Iterator;
}
