<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\SetToolPermissionCommandHandler;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\ToolKey;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Set when the assistant may use one of a connection's tools.
 */
#[Handler(SetToolPermissionCommandHandler::class)]
class SetToolPermissionCommand
{
    public Id|ConnectionEntity $connection;
    public ToolKey $key;
    public Permission $permission;

    public function __construct(
        string|Id|ConnectionEntity $connection,
        string|ToolKey $key,
        string|Permission $permission,
    ) {
        $this->connection = is_string($connection) ? new Id($connection) : $connection;
        $this->key = $key instanceof ToolKey ? $key : new ToolKey($key);
        $this->permission = $permission instanceof Permission ? $permission : Permission::from($permission);
    }
}
