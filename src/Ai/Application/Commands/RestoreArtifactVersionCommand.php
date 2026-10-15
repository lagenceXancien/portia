<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\RestoreArtifactVersionCommandHandler;
use Ai\Domain\Entities\ArtifactEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(RestoreArtifactVersionCommandHandler::class)]
class RestoreArtifactVersionCommand
{
    public Id|ArtifactEntity $artifact;

    public function __construct(
        string|Id|ArtifactEntity $artifact,
        public int $version,
    ) {
        $this->artifact = is_string($artifact) ? new Id($artifact) : $artifact;
    }
}
