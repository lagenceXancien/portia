<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\ConversationSummaryEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ConversationSummaryRepositoryInterface
{
    public function findByConversationId(Id $conversationId): ?ConversationSummaryEntity;

    /**
     * @param list<Id> $conversationIds
     * @return array<string, ConversationSummaryEntity> Keyed by conversation UUID string.
     */
    public function findByConversationIds(array $conversationIds): array;

    /**
     * Searches episodic summaries belonging to the user in this workspace,
     * ranked by lexical relevance + recency.
     *
     * @return list<ConversationSummaryEntity>
     */
    public function searchForUser(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        int $limit = 10,
    ): array;

    public function save(ConversationSummaryEntity $summary): void;
}
