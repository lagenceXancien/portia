<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ReadConnectionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;

class ReadConnectionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
    ) {}

    /**
     * @throws ConnectionNotFoundException
     */
    public function handle(ReadConnectionCommand $cmd): ConnectionEntity
    {
        return $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);
    }
}
