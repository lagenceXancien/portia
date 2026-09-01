<?php

declare(strict_types=1);

namespace Dataset\Application\Commands;

use Dataset\Application\CommandHandlers\DeleteDataUnitCommandHandler;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(DeleteDataUnitCommandHandler::class)]
class DeleteDataUnitCommand
{
    public Id|AbstractDataUnitEntity $id;

    public function __construct(string|Id|AbstractDataUnitEntity $id)
    {
        $this->id = is_string($id)
            ? new Id($id)
            : $id;
    }
}
