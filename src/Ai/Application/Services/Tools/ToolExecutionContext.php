<?php

declare(strict_types=1);

namespace Ai\Application\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Server-owned identity, reusable by chat and durable missions. */
final readonly class ToolExecutionContext
{
    public function __construct(public WorkspaceEntity $workspace, public UserEntity $user,
        public ?string $missionId = null, public ?ConversationEntity $conversation = null) {}
}
