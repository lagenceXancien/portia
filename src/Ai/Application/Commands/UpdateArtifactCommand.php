<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\UpdateArtifactCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\ArtifactKind;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(UpdateArtifactCommandHandler::class)]
class UpdateArtifactCommand
{
    /**
     * Either a list of patches or a full replacement, never both. Patches are
     * the normal path — a rewrite is only for changes too sweeping to express
     * as edits.
     *
     * @param list<array{old_string:string,new_string:string}> $edits
     */
    public function __construct(
        public ConversationEntity $conversation,
        public string $identifier,

        public array $edits = [],
        public ?string $content = null,
        public ?string $title = null,
        public ?ArtifactKind $kind = null,
    ) {}
}
