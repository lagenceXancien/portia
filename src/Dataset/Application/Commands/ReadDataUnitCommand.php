<?php

declare(strict_types=1);

namespace Dataset\Application\Commands;

use Dataset\Application\CommandHandlers\ReadDataUnitCommandHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(ReadDataUnitCommandHandler::class)]
class ReadDataUnitCommand
{
    public Id $id;

    public function __construct(string|Id $id)
    {
        $this->id = is_string($id) ? new Id($id) : $id;
    }
}
