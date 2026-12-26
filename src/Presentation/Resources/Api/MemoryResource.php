<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\MemoryEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class MemoryResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private MemoryEntity $memory
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        $memory = $this->memory;

        return [
            'object' => 'memory',
            'id' => $memory->getId(),
            'visibility' => $memory->getVisibility(),
            'is_temporary' => $memory->isTemporary(),
            'expires_at' => new DateTimeResource($memory->getExpiresAt()),
            'created_at' => new DateTimeResource($memory->getCreatedAt()),
            'updated_at' => new DateTimeResource($memory->getUpdatedAt()),
            'content' => $memory->getContent(),
            'title' => $memory->getTitle(),
            'kind' => $memory->getKind()->value,
            'valid_until' => new DateTimeResource($memory->getValidUntil()),
            'is_expired' => $memory->isExpired(),
            'is_pinned' => $memory->isPinned(),
            // What an Agent remembers says whose it is, whom it serves, and the conversation it comes from.
            'agent' => $memory->hasMeta('memory_agent') ? [
                'id' => $memory->getMeta('memory_agent'),
                'name' => $memory->getMeta('memory_agent_name'),
            ] : null,
            'scope' => $memory->getMeta('memory_scope') ?? 'person',
            'project' => $memory->getWorkFolder()?->getName(),
            'conversation_id' => $memory->getMeta('memory_from'),
            'user' => new UserResource($memory->getUser()),
        ];
    }
}
