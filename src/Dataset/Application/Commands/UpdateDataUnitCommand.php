<?php

declare(strict_types=1);

namespace Dataset\Application\Commands;

use Ai\Domain\ValueObjects\Visibility;
use Dataset\Application\CommandHandlers\UpdateDataUnitCommandHandler;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\ValueObjects\Title;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(UpdateDataUnitCommandHandler::class)]
class UpdateDataUnitCommand
{
    public Id|AbstractDataUnitEntity $id;

    public ?Title $title = null;
    public ?Visibility $visibility = null;

    public function __construct(
        string|Id|AbstractDataUnitEntity $id,
    ) {
        $this->id = is_string($id) ? new Id($id) : $id;
    }

    public function setTitle(?string $title): void
    {
        $this->title = new Title($title);
    }

    public function setVisibility(int $visibility): void
    {
        $this->visibility = Visibility::from($visibility);
    }
}
