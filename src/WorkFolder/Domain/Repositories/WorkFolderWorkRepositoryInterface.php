<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderWorkEntity;
use WorkFolder\Domain\Exceptions\WorkFolderWorkNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;

interface WorkFolderWorkRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderWorkEntity $work): static;

    public function remove(WorkFolderWorkEntity $work): static;

    /**
     * @throws WorkFolderWorkNotFoundException
     */
    public function ofId(Id $id): WorkFolderWorkEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function filterByState(WorkFolderWorkState $state): static;

    public function dueFirst(): static;

    public function recentFirst(): static;
}
