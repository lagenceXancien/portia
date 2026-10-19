<?php

declare(strict_types=1);

namespace VisualStudio\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use Workspace\Domain\Entities\WorkspaceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

interface VisualStudioProjectRepositoryInterface extends RepositoryInterface
{
    public function add(VisualStudioProjectEntity $project): static;

    public function remove(VisualStudioProjectEntity $project): static;

    /**
     * @throws VisualStudioProjectNotFoundException
     */
    public function ofId(Id $id): VisualStudioProjectEntity;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByWorkFolder(WorkFolderEntity $folder): static;

    public function filterByUser(UserEntity $user): static;

    /** @param Id|array<Id> $ids */
    public function filterById(Id|array $ids): static;

    public function filterByStatus(string $status): static;

    public function sortByUpdated(SortDirection $dir): static;

    public function sortByCreated(SortDirection $dir): static;
}
