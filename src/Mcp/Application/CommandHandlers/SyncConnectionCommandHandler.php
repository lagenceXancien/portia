<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\SyncConnectionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Mcp\Infrastructure\Sync\SyncResult;
use Mcp\Infrastructure\Sync\ToolSynchroniser;

class SyncConnectionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
        private ToolSynchroniser $synchroniser,
    ) {}

    /**
     * @throws ConnectionNotFoundException
     * @throws SignInRequiredException
     * @throws SyncFailedException
     */
    public function handle(SyncConnectionCommand $cmd): SyncResult
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);

        return $this->synchroniser->sync($connection);
    }
}
