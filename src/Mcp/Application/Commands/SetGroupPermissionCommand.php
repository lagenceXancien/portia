<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\SetGroupPermissionCommandHandler;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\ToolGroup;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Set one permission for every usable tool in a group -- the bulk choice
 * at the top of each group on the permissions page.
 */
#[Handler(SetGroupPermissionCommandHandler::class)]
class SetGroupPermissionCommand
{
    public Id|ConnectionEntity $connection;
    public ToolGroup $group;
    public Permission $permission;

    public function __construct(
        string|Id|ConnectionEntity $connection,
        string|ToolGroup $group,
        string|Permission $permission,
    ) {
        $this->connection = is_string($connection) ? new Id($connection) : $connection;
        $this->group = $group instanceof ToolGroup ? $group : ToolGroup::from($group);
        $this->permission = $permission instanceof Permission ? $permission : Permission::from($permission);
    }
}
