<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use Iterator;
use DateTimeInterface;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Exceptions\WorkFolderItemNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WorkFolderItemRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderItemEntity $item): static;

    public function remove(WorkFolderItemEntity $item): static;

    /**
     * @throws WorkFolderItemNotFoundException
     */
    public function ofId(Id $id): WorkFolderItemEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByType(WorkFolderItemType $type): static;

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static;

    public function sortByCreated(SortDirection $dir): static;

    /**
     * @return Iterator<WorkFolderItemEntity>
     */
    public function recentFirst(): Iterator;
}
