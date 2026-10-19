<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\ConnectCommandHandler;
use Mcp\Domain\Entities\ConnectionEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(ConnectCommandHandler::class)]
class ConnectCommand
{
    public Id|ConnectionEntity $connection;

    public function __construct(string|Id|ConnectionEntity $connection)
    {
        $this->connection = is_string($connection) ? new Id($connection) : $connection;
    }
}
