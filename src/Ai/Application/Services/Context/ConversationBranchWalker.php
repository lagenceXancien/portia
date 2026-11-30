<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;

/**
 * Walks the active parent chain of a conversation branch from leaf to root,
 * stopping immediately at the closest compaction checkpoint on that branch.
 *
 * Sibling branches (created by regeneration or editing) never collide because
 * only checkpoints whose `upToMessageId` lies directly on the active ancestor
 * chain are selected.
 */
final class ConversationBranchWalker
{
    private const MAX_DEPTH = 2000;

    /**
     * @param array<string, CompactionSnapshot> $checkpointsByMessageId
     *        Checkpoints keyed by their `upToMessageId` UUID string.
     */
    public function walk(
        MessageEntity $leaf,
        array $checkpointsByMessageId = [],
    ): BranchWalkResult {
        $reversed = [];
        $visited = [];
        $matchedCheckpoint = null;
        $current = $leaf;
        $depth = 0;

        while ($current !== null && $depth < self::MAX_DEPTH) {
            $id = (string) $current->getId()->getValue();
            if (isset($visited[$id])) {
                break;
            }
            $visited[$id] = true;
            $depth++;

            // If this ancestor is a compaction boundary and NOT the leaf itself,
            // it and everything before it are already summarized in the checkpoint.
            if ($depth > 1 && isset($checkpointsByMessageId[$id])) {
                $matchedCheckpoint = $checkpointsByMessageId[$id];
                break;
            }

            $reversed[] = $current;
            $current = $current->getParent();
        }

        return new BranchWalkResult(
            checkpoint: $matchedCheckpoint,
            messagesAfterCheckpoint: array_reverse($reversed),
        );
    }
}
