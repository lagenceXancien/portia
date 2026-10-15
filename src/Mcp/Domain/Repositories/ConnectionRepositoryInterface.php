<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\ValueObjects\ConnectionState;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ConnectionRepositoryInterface extends RepositoryInterface
{
    public function add(ConnectionEntity $connection): static;

    public function remove(ConnectionEntity $connection): static;

    /**
     * Re-read the connection from the database, discarding unsaved changes
     * to it -- to see what another request has written since it was loaded.
     */
    public function reload(ConnectionEntity $connection): void;

    /**
     * @throws ConnectionNotFoundException
     */
    public function ofId(Id $id): ConnectionEntity;

    /**
     * A user's connection to a connector within a workspace, if they have
     * one. There is at most one.
     */
    public function ofUser(
        ConnectorEntity $connector,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ?ConnectionEntity;

    public function filterByConnector(Id|ConnectorEntity $connector): static;

    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    public function filterByUser(Id|UserEntity $user): static;

    public function filterByState(ConnectionState $state): static;

    /**
     * Connections whose tool listing is due for a refresh, most overdue
     * first: working, switched on, on a connector that is switched on, and
     * past their scheduled refresh.
     */
    public function filterByRefreshDue(): static;

    /** Oldest first, or newest first. */
    public function sort(SortDirection $dir): static;

    /** @return Traversable<int,ConnectionEntity> */
    public function startingAfter(ConnectionEntity $cursor): Traversable;

    /** @return Traversable<int,ConnectionEntity> */
    public function endingBefore(ConnectionEntity $cursor): Traversable;
}
