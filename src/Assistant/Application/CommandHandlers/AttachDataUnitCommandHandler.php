<?php

declare(strict_types=1);

namespace Assistant\Application\CommandHandlers;

use Assistant\Application\Commands\AttachDataUnitCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use DomainException;

class AttachDataUnitCommandHandler
{
    public function __construct(
        private AssistantRepositoryInterface $repo,
        private DataUnitRepositoryInterface $durepo,
    ) {
    }

    /**
     * @throws AssistantNotFoundException
     * @throws DataUnitNotFoundException
     */
    public function handle(AttachDataUnitCommand $cmd): AssistantEntity
    {
        $assistant = $cmd->assistant instanceof AssistantEntity
            ? $cmd->assistant
            : $this->repo->ofId($cmd->assistant);

        $unit = $cmd->unit instanceof AbstractDataUnitEntity
            ? $cmd->unit
            : $this->durepo->ofId($cmd->unit);

        $assistantWorkspace = $assistant->getWorkspace();
        $unitWorkspace = $unit->getWorkspace();
        $systemPair = !$assistantWorkspace
            && !$unitWorkspace
            && !$assistant->getUser()
            && !$unit->getUser();
        $sameWorkspace = $assistantWorkspace
            && $unitWorkspace
            && $assistantWorkspace->getId()->equals($unitWorkspace->getId());

        if (!$systemPair && !$sameWorkspace) {
            throw new DomainException(
                'Source and assistant must belong to the same workspace.'
            );
        }

        $assistant->addDataUnit($unit);

        return $assistant;
    }
}
