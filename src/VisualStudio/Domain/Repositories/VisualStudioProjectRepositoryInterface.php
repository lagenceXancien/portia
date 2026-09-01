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

interface VisualStudioProjectRepositoryInterface extends RepositoryInterface
{
    public function add(VisualStudioProjectEntity $project): static;

    public function remove(VisualStudioProjectEntity $project): static;

    /**
     * @throws VisualStudioProjectNotFoundException
     */
    public function ofId(Id $id): VisualStudioProjectEntity;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByUser(UserEntity $user): static;

    public function filterByStatus(string $status): static;

    public function sortByUpdated(SortDirection $dir): static;

    public function sortByCreated(SortDirection $dir): static;
}
