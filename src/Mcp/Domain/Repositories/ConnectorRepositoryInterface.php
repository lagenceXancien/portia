<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Category\Domain\Entities\CategoryEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Mcp\Domain\ValueObjects\Slug;
use Mcp\Domain\ValueObjects\Status;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ConnectorRepositoryInterface extends RepositoryInterface
{
    public function add(ConnectorEntity $connector): static;

    public function remove(ConnectorEntity $connector): static;

    /**
     * @throws ConnectorNotFoundException
     */
    public function ofId(Id $id): ConnectorEntity;

    /**
     * A catalogue connector by its slug, which is how a plugin updates the
     * entries it registered.
     */
    public function ofSlug(Slug $slug): ?ConnectorEntity;

    public function filterByScope(ConnectorScope $scope): static;

    /** Connectors a workspace added itself. */
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    public function filterByStatus(Status $status): static;

    /** Connectors filed under a category. */
    public function filterByCategory(Id|CategoryEntity $category): static;

    /** Name, slug or server address containing the query. */
    public function search(string $query): static;

    /** Oldest first, or newest first. */
    public function sort(SortDirection $dir): static;

    /** @return Traversable<int,ConnectorEntity> */
    public function startingAfter(ConnectorEntity $cursor): Traversable;

    /** @return Traversable<int,ConnectorEntity> */
    public function endingBefore(ConnectorEntity $cursor): Traversable;
}
