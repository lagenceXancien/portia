<?php

declare(strict_types=1);

namespace Preset\Application\Commands;

use Preset\Application\CommandHandlers\CreatePresetDataUnitCommandHandler;
use Preset\Domain\Entities\PresetEntity;
use Dataset\Domain\ValueObjects\Url;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CreatePresetDataUnitCommandHandler::class)]
class CreatePresetDataUnitCommand
{
    public Id|PresetEntity $preset;
    public ?UploadedFileInterface $file = null;
    public ?Url $url = null;
    public ?WorkspaceEntity $workspace = null;

    public function __construct(string|Id|PresetEntity $preset)
    {
        $this->preset = is_string($preset) ? new Id($preset) : $preset;
    }

    public function setUrl(string $url): void
    {
        $this->url = new Url($url);
    }
}
