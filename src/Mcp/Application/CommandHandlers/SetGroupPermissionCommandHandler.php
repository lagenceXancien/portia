<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\SetGroupPermissionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;

class SetGroupPermissionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
    ) {}

    /**
     * Unavailable tools are left alone: they cannot be used whatever their
     * permission, and have no control on the page.
     *
     * @return int How many tools were set.
     * @throws ConnectionNotFoundException
     */
    public function handle(SetGroupPermissionCommand $cmd): int
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);

        $count = 0;

        foreach ($connection->getTools() as $tool) {
            // Only tools the model can use: an interface-only tool is not
            // governed by a permission here.
            if (
                $tool->getGroup() === $cmd->group
                && $tool->getValidity()->isValid
                && $tool->getVisibility()->isModelVisible()
            ) {
                $tool->setPermission($cmd->permission);
                $count++;
            }
        }

        return $count;
    }
}
