<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\SetToolPermissionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Exceptions\ToolNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ToolRepositoryInterface;

class SetToolPermissionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $connections,
        private ToolRepositoryInterface $tools,
    ) {}

    /**
     * @throws ConnectionNotFoundException
     * @throws ToolNotFoundException The key is unknown, or belongs to
     *  another connection -- keys are global, so the connection is checked.
     */
    public function handle(SetToolPermissionCommand $cmd): ToolEntity
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->connections->ofId($cmd->connection);

        $tool = $this->tools->ofKey($cmd->key);

        if ($tool === null || !$tool->getConnection()->getId()->equals($connection->getId())) {
            throw new ToolNotFoundException($cmd->key->value);
        }

        $tool->setPermission($cmd->permission);
        return $tool;
    }
}
