<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Dataset\Application\Commands\ReadDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;

class ReadDataUnitCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo
    ) {}

    /**
     * @throws DataUnitNotFoundException
     */
    public function handle(ReadDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        return $this->repo->ofId($cmd->id);
    }
}
