<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\CountConnectorsCommand;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;

class CountConnectorsCommandHandler
{
    public function __construct(
        private ConnectorRepositoryInterface $repo,
    ) {}

    public function handle(CountConnectorsCommand $cmd): int
    {
        return self::filter($this->repo, $cmd)->count();
    }

    /**
     * The filters counting and listing share.
     */
    public static function filter(
        ConnectorRepositoryInterface $connectors,
        CountConnectorsCommand $cmd
    ): ConnectorRepositoryInterface {
        if ($cmd->scope) {
            $connectors = $connectors->filterByScope($cmd->scope);
        }

        if ($cmd->workspace) {
            $connectors = $connectors->filterByWorkspace($cmd->workspace);
        }

        if ($cmd->status) {
            $connectors = $connectors->filterByStatus($cmd->status);
        }

        if ($cmd->category) {
            $connectors = $connectors->filterByCategory($cmd->category);
        }

        if ($cmd->query) {
            $connectors = $connectors->search($cmd->query);
        }

        return $connectors;
    }
}
