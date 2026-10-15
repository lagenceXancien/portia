<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\DeleteConnectorCommand;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;

class DeleteConnectorCommandHandler
{
    public function __construct(
        private ConnectorRepositoryInterface $repo,
    ) {}

    /**
     * Deletes the connector and, through the database, every user's
     * connection to it with their tools and credentials.
     *
     * @throws ConnectorNotFoundException
     */
    public function handle(DeleteConnectorCommand $cmd): void
    {
        $connector = $this->repo->ofId($cmd->id);

        $this->repo->remove($connector);
    }
}
