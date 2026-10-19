<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\MessageEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ToolInterface
{
    public function isEnabled(): bool;
    public function getDescription(): string;
    public function getDefinitions(): array;

    /**
     * @param ConversationEntity $conversation The conversation context
     * @param WorkspaceEntity $workspace The workspace context
     * @param UserEntity $user The user context
     * @param VectorSearchContextInterface|null $assistant The context for knowledge base search
     * @param array|null $params The parameters for the tool
     */
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse;

    /**
     * @return string|null
     */
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string;
}
