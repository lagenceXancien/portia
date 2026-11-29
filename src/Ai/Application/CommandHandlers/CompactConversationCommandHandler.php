<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\CompactConversationCommand;
use Ai\Application\Services\Context\ConversationCompactionService;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ramsey\Uuid\Uuid;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class CompactConversationCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private WorkspaceRepositoryInterface $wsRepo,
        private ConversationCompactionService $compaction,
    ) {
    }

    public function handle(CompactConversationCommand $cmd): ?ConversationCompactionEntity
    {
        $workspace = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $conversation = $cmd->conversation instanceof ConversationEntity
            ? $cmd->conversation
            : $this->repo->ofId($cmd->conversation);

        if (
            !$conversation instanceof ConversationEntity
            || !$conversation->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new LibraryItemNotFoundException(
                $cmd->conversation instanceof ConversationEntity
                    ? $cmd->conversation->getId()
                    : $cmd->conversation
            );
        }

        $leaf = $cmd->leafMessageId !== null
            ? $conversation->findMessage($cmd->leafMessageId)
            : $conversation->getLastMessage();

        if ($leaf === null) {
            return null;
        }

        $model = $cmd->model ?? $leaf->getModel();
        if (!$model->value) {
            $model = new Model('openrouter/openai/gpt-6-luna');
        }

        return $this->compaction->compactManually(
            $conversation,
            $leaf,
            $model,
            Uuid::uuid7()->toString(),
        );
    }
}
