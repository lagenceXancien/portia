<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\CountConnectionsCommand;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;

class CountConnectionsCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
    ) {}

    public function handle(CountConnectionsCommand $cmd): int
    {
        return self::filter($this->repo, $cmd)->count();
    }

    /**
     * The filters counting and listing share.
     */
    public static function filter(
        ConnectionRepositoryInterface $connections,
        CountConnectionsCommand $cmd
    ): ConnectionRepositoryInterface {
        if ($cmd->connector) {
            $connections = $connections->filterByConnector($cmd->connector);
        }

        if ($cmd->workspace) {
            $connections = $connections->filterByWorkspace($cmd->workspace);
        }

        if ($cmd->user) {
            $connections = $connections->filterByUser($cmd->user);
        }

        if ($cmd->state) {
            $connections = $connections->filterByState($cmd->state);
        }

        return $connections;
    }
}
