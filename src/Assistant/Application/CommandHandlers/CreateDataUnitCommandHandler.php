<?php

declare(strict_types=1);

namespace Assistant\Application\CommandHandlers;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Application\Commands\CreateDataUnitCommand;
use Assistant\Application\Commands\AttachDataUnitCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Application\CommandHandlers\CreateDataUnitCommandHandler as ModernCreateDataUnitCommandHandler;
use Dataset\Application\Commands\CreateDataUnitCommand as ModernCreateDataUnitCommand;
use Dataset\Application\Services\DataUnitCleanupService;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use RuntimeException;
use Throwable;

class CreateDataUnitCommandHandler
{
    public function __construct(
        private AssistantRepositoryInterface $repo,
        private ModernCreateDataUnitCommandHandler $modernHandler,
        private AttachDataUnitCommandHandler $attachHandler,
        private DataUnitCleanupService $cleanup,
    ) {
    }

    public function handle(CreateDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        $assistant = $cmd->assistant instanceof AssistantEntity
            ? $cmd->assistant
            : $this->repo->ofId($cmd->assistant);

        $item = $cmd->file ?? $cmd->url;
        if ($item === null) {
            throw new RuntimeException('Invalid command');
        }

        $modern = new ModernCreateDataUnitCommand($item);
        $modern->workspace = $cmd->workspace;
        $modern->user = $assistant->getUser();
        $modern->visibility = Visibility::PRIVATE;
        $unit = $this->modernHandler->handle($modern);

        try {
            $this->attachHandler->handle(new AttachDataUnitCommand($assistant, $unit));
        } catch (Throwable $error) {
            try {
                $this->cleanup->remove($unit);
            } catch (Throwable) {
                // Preserve the original attachment error.
            }
            throw $error;
        }

        return $unit;
    }
}
