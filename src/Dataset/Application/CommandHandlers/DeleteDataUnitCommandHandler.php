<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Dataset\Application\Commands\DeleteDataUnitCommand;
use Dataset\Application\Services\DataUnitCleanupService;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;

class DeleteDataUnitCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
        private DataUnitCleanupService $cleanup,
    ) {}

    /**
     * @throws DataUnitNotFoundException
     */
    public function handle(DeleteDataUnitCommand $cmd): void
    {
        $unit = $cmd->id instanceof AbstractDataUnitEntity
            ? $cmd->id
            : $this->repo->ofId($cmd->id);

        $this->cleanup->remove($unit);
    }
}
