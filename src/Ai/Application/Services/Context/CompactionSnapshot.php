<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

/**
 * Lightweight immutable view of a persisted ConversationCompactionEntity.
 * Allows WorkingContextBuilder and ConversationBranchWalker to stay decoupled
 * from Doctrine until persistence is wired in Lot 3.
 */
final readonly class CompactionSnapshot
{
    public function __construct(
        public string $id,
        public string $upToMessageId,
        public string $summaryText,
        public int $summaryTokens,
        public int $compactedMessageCount,
    ) {
    }
}
