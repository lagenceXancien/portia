<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\ReadArtifactCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(ReadArtifactCommandHandler::class)]
class ReadArtifactCommand
{
    public function __construct(
        public ConversationEntity $conversation,
        public string $identifier,
    ) {}
}
