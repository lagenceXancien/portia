<?php

declare(strict_types=1);

namespace Composio\Domain\Repositories;

use Composio\Domain\Entities\ComposioExecutionEntity;
use DateTimeImmutable;
use Shared\Domain\ValueObjects\Id;

interface ComposioExecutionRepositoryInterface
{
    public function add(ComposioExecutionEntity $execution): void;

    /** How many actions this workspace has run since a moment. */
    public function countSince(Id $workspaceId, DateTimeImmutable $since): int;

    /**
     * The last actions run, newest first, across every workspace.
     *
     * @return list<ComposioExecutionEntity>
     */
    public function recent(int $limit): array;

    /**
     * How the whole installation has been using its Composio quota.
     *
     * @return array{total:int,failed:int,workspaces:int}
     */
    public function summarySince(DateTimeImmutable $since): array;
}
