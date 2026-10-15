<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\DeleteConnectionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;

class DeleteConnectionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
    ) {}

    /**
     * Disconnect: the connection goes, with the user's credentials, tools
     * and the permissions they set.
     *
     * @throws ConnectionNotFoundException
     */
    public function handle(DeleteConnectionCommand $cmd): void
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);

        $this->repo->remove($connection);
    }
}
