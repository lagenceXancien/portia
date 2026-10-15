<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\ReadArtifactCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\ArtifactNotFoundException;
use Ai\Domain\Repositories\ArtifactRepositoryInterface;

class ReadArtifactCommandHandler
{
    public function __construct(
        private ArtifactRepositoryInterface $repo,
    ) {}

    /**
     * @throws ArtifactNotFoundException
     */
    public function handle(ReadArtifactCommand $cmd): ArtifactEntity
    {
        return $this->repo->ofIdentifier(
            $cmd->conversation,
            $cmd->identifier
        );
    }
}
