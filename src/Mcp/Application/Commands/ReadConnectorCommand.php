<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\ReadConnectorCommandHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(ReadConnectorCommandHandler::class)]
class ReadConnectorCommand
{
    public Id $id;

    public function __construct(string|Id $id)
    {
        $this->id = is_string($id) ? new Id($id) : $id;
    }
}
