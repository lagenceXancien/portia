<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\ConversationEntity;

/**
 * Provides persisted compaction checkpoints for a conversation, keyed by their
 * `up_to_message_id` UUID string.
 */
interface CompactionSnapshotProviderInterface
{
    /**
     * @return array<string, CompactionSnapshot>
     */
    public function forConversation(ConversationEntity $conversation): array;
}
