<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WatchQuotaTransactionInterface
{
    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function forWorkspace(WorkspaceEntity $workspace, callable $operation): mixed;

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function forWatch(
        WatchEntity $watch,
        callable $operation,
        ?WatchRunEntity $run = null,
    ): mixed;
}
