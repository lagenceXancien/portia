<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderLinkNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

interface WorkFolderLinkRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderLinkEntity $link): static;

    public function remove(WorkFolderLinkEntity $link): static;

    /**
     * @throws WorkFolderLinkNotFoundException
     */
    public function ofId(Id $id): WorkFolderLinkEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function filterFolderLevel(): static;

    public function filterTaskLevel(): static;

    public function filterByTask(WorkFolderTaskEntity $task): static;

    /** @param list<WorkFolderTaskEntity> $tasks */
    public function filterByTasks(array $tasks): static;

    public function filterByType(WorkFolderLinkType $type): static;

    public function filterByResource(WorkFolderLinkType $type, Id $resourceId): static;

    public function withOverviewRelations(): static;

    /**
     * @return Iterator<WorkFolderLinkEntity>
     */
    public function recentFirst(): Iterator;
}
