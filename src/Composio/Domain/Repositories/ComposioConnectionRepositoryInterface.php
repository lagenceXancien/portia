<?php

declare(strict_types=1);

namespace Composio\Domain\Repositories;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Shared\Domain\ValueObjects\Id;

interface ComposioConnectionRepositoryInterface
{
    public function add(ComposioConnectionEntity $connection): void;

    public function remove(ComposioConnectionEntity $connection): void;

    public function findForUserAndToolkit(
        Id $workspaceId,
        Id $userId,
        string $toolkit,
    ): ?ComposioConnectionEntity;

    /** @return list<ComposioConnectionEntity> */
    public function listForUser(Id $workspaceId, Id $userId): array;

    /**
     * Every connection this person holds, in any workspace.
     *
     * Account erasure is not scoped to a workspace: leaving one behind would
     * leave a live credential at Composio for someone who no longer exists
     * here.
     *
     * @return list<ComposioConnectionEntity>
     */
    public function listForSubject(Id $userId): array;

    /**
     * Active Composio connections across workspaces, oldest updated first,
     * for bounded periodic health probing (PR D).
     *
     * @return list<ComposioConnectionEntity>
     */
    public function listActive(int $limit = 100, int $offset = 0): array;
}
