<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\CompactConversationCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CompactConversationCommandHandler::class)]
final class CompactConversationCommand
{
    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;
    public Id|ConversationEntity $conversation;
    public ?Id $leafMessageId;
    public ?Model $model;

    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
        string|Id|ConversationEntity $conversation,
        null|string|Id $leafMessageId = null,
        null|string|Model $model = null,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
        $this->conversation = is_string($conversation) ? new Id($conversation) : $conversation;
        $this->leafMessageId = is_string($leafMessageId) ? new Id($leafMessageId) : $leafMessageId;
        $this->model = is_string($model) ? new Model($model) : $model;
    }
}
