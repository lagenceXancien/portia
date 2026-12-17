<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\DismissQuestionsCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Close a clarifying-questions card without answering it and without resuming
 * the turn, so the user can type instead.
 *
 * Distinct from submitting all-skipped answers, which does resume: there the
 * user wants an answer built on assumptions, here they want the floor.
 */
#[Handler(DismissQuestionsCommandHandler::class)]
class DismissQuestionsCommand
{
    public Id|WorkspaceEntity $workspace;
    public Id|ConversationEntity $conversation;
    public Id|MessageEntity $message;

    /** What the card posted, when closing it is itself the answer (a linked conversation). Null = declined. */
    public ?array $answers = null;

    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|ConversationEntity $conversation,
        string|Id|MessageEntity $message,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->conversation = is_string($conversation) ? new Id($conversation) : $conversation;
        $this->message = is_string($message) ? new Id($message) : $message;
    }
}
