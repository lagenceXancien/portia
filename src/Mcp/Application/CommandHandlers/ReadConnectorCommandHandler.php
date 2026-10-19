<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ReadConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;

class ReadConnectorCommandHandler
{
    public function __construct(
        private ConnectorRepositoryInterface $repo,
    ) {}

    /**
     * @throws ConnectorNotFoundException
     */
    public function handle(ReadConnectorCommand $cmd): ConnectorEntity
    {
        return $this->repo->ofId($cmd->id);
    }
}
