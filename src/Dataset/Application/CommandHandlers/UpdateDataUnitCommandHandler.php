<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Dataset\Application\Commands\UpdateDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;

class UpdateDataUnitCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
    ) {}

    /**
     * @throws DataUnitNotFoundException
     */
    public function handle(UpdateDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        $unit =
            $cmd->id instanceof AbstractDataUnitEntity
            ? $cmd->id : $this->repo->ofId($cmd->id);

        if ($cmd->title) {
            $unit->setTitle($cmd->title);
        }

        if ($cmd->visibility) {
            $unit->setVisibility($cmd->visibility);
        }

        return $unit;
    }
}
