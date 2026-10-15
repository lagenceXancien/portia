<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\CreateArtifactCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\ArtifactFormat;
use Ai\Domain\ValueObjects\ArtifactKind;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CreateArtifactCommandHandler::class)]
class CreateArtifactCommand
{
    public function __construct(
        public WorkspaceEntity $workspace,
        public UserEntity $user,
        public ConversationEntity $conversation,

        public string $identifier,
        public string $title,
        public ArtifactFormat $format,
        public string $content,

        public ?ArtifactKind $kind = null,
        public ?string $language = null,
    ) {}
}
