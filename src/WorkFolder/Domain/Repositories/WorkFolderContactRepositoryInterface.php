<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;

interface WorkFolderContactRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderContactEntity $contact): static;

    public function remove(WorkFolderContactEntity $contact): static;

    /**
     * @throws WorkFolderContactNotFoundException
     */
    public function ofId(Id $id): WorkFolderContactEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function sortByCreated(SortDirection $dir): static;

    /**
     * @return Iterator<WorkFolderContactEntity>
     */
    public function recentFirst(): Iterator;
}
