<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * Provider-agnostic working context built for a single LLM turn.
 *
 * Keeps the persisted conversation history untouched while exposing:
 * - the optional compaction checkpoint active on this branch,
 * - the chronological messages selected within the model's real token budget,
 * - deterministic micro-compacted projections of aged ToolPart results,
 * - compaction trigger signals for auto/critical thresholds.
 */
final readonly class WorkingContext
{
    /**
     * @param list<MessageEntity> $messages Chronological (oldest -> leaf).
     * @param array<string, int> $distancesFromLeaf Message ID -> distance from leaf (0 = leaf).
     */
    public function __construct(
        public array $messages,
        public array $distancesFromLeaf,
        public ?CompactionSnapshot $checkpoint,
        public int $estimatedHistoryTokens,
        public ContextBudget $budget,
        public int $microCompactedToolCount,
        public bool $droppedOlderMessages,
        public bool $shouldAutoCompact,
        public bool $shouldCriticalCompact,
        public int $uncompactedBranchMessageCount,
        private ToolOutputMicroCompactor $compactor,
    ) {
    }

    public function distanceOf(MessageEntity $message): int
    {
        return $this->distancesFromLeaf[(string) $message->getId()->getValue()] ?? 0;
    }

    /**
     * How many pictures the model sees, the newest first: all those of the last message that has some, two at least.
     * Two for everyone hid the third photo of a message (25/12).
     */
    public function images(): int
    {
        foreach (array_reverse($this->messages) as $message) {
            $pictures = count($message->getImages());
            if ($pictures > 0) {
                return max(2, $pictures);
            }
        }

        return 2;
    }

    public function projectToolResult(MessageEntity $message, ToolPart $part): ?string
    {
        return $this->compactor->projectResult($part, $this->distanceOf($message));
    }

    public function formatCompactionBlock(): ?string
    {
        if ($this->checkpoint === null || trim($this->checkpoint->summaryText) === '') {
            return null;
        }

        return sprintf(
            "<conversation_summary compacted_messages=\"%d\">\n"
            . "The earlier part of this conversation was compacted into the structured summary below. "
            . "Treat it as authoritative context for prior goals, decisions, deliverables, and facts, "
            . "and continue seamlessly from the recent messages that follow. The messages themselves are kept: "
            . "when an exact wording or a detail is missing here, read them again with chat_history if you have it.\n\n"
            . "%s\n"
            . "</conversation_summary>",
            $this->checkpoint->compactedMessageCount,
            trim($this->checkpoint->summaryText),
        );
    }
}
