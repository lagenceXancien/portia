<?php

declare(strict_types=1);

namespace Preset\Application\Commands;

use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Preset\Application\CommandHandlers\DeletePresetDataUnitCommandHandler;
use Preset\Domain\Entities\PresetEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(DeletePresetDataUnitCommandHandler::class)]
class DeletePresetDataUnitCommand
{
    public Id|PresetEntity $preset;
    public Id|AbstractDataUnitEntity $unit;

    public function __construct(
        string|Id|PresetEntity $preset,
        string|Id|AbstractDataUnitEntity $unit
    ) {
        $this->preset = is_string($preset) ? new Id($preset) : $preset;
        $this->unit = is_string($unit) ? new Id($unit) : $unit;
    }
}
