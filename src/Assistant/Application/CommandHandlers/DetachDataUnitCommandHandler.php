<?php

declare(strict_types=1);

namespace Assistant\Application\CommandHandlers;

use Assistant\Application\Commands\DetachDataUnitCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;

class DetachDataUnitCommandHandler
{
    public function __construct(
        private AssistantRepositoryInterface $repo,
    ) {
    }

    /**
     * @throws AssistantNotFoundException
     */
    public function handle(DetachDataUnitCommand $cmd): AssistantEntity
    {
        $assistant = $cmd->assistant instanceof AssistantEntity
            ? $cmd->assistant
            : $this->repo->ofId($cmd->assistant);

        $assistant->removeDataUnit($cmd->unit);

        return $assistant;
    }
}
