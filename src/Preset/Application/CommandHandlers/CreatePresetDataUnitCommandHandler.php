<?php

declare(strict_types=1);

namespace Preset\Application\CommandHandlers;

use Dataset\Application\Services\DataUnitService;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Preset\Application\Commands\CreatePresetDataUnitCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use RuntimeException;

class CreatePresetDataUnitCommandHandler
{
    public function __construct(
        private PresetRepositoryInterface $repo,
        private DataUnitService $service,
    ) {}

    public function handle(CreatePresetDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        $preset = $cmd->preset instanceof PresetEntity
            ? $cmd->preset
            : $this->repo->ofId($cmd->preset);

        if ($cmd->file) {
            return $this->service->createFromFile($cmd->file, $preset, $cmd->workspace);
        }

        if ($cmd->url) {
            return $this->service->createFromUrl($cmd->url, $preset, $cmd->workspace);
        }

        throw new RuntimeException('Invalid command');
    }
}
