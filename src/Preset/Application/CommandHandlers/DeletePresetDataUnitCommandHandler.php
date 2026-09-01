<?php

declare(strict_types=1);

namespace Preset\Application\CommandHandlers;

use Dataset\Application\Services\DataUnitService;
use Preset\Application\Commands\DeletePresetDataUnitCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Repositories\PresetRepositoryInterface;

class DeletePresetDataUnitCommandHandler
{
    public function __construct(
        private PresetRepositoryInterface $repo,
        private DataUnitService $service,
    ) {}

    public function handle(DeletePresetDataUnitCommand $cmd): PresetEntity
    {
        $preset = $cmd->preset instanceof PresetEntity
            ? $cmd->preset
            : $this->repo->ofId($cmd->preset);

        $this->service->remove($preset, $cmd->unit);

        return $preset;
    }
}
