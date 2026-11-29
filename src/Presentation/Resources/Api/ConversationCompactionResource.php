<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ConversationCompactionEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

final class ConversationCompactionResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ConversationCompactionEntity $compaction,
        private bool $includeSummary = true,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $data = [
            'object' => 'conversation_compaction',
            'id' => $this->compaction->getId(),
            'up_to_message_id' => $this->compaction->getUpToMessage()->getId(),
            'previous_compaction_id' => $this->compaction->getPreviousCompaction()?->getId(),
            'trigger_type' => $this->compaction->getTriggerType(),
            'summary_tokens' => $this->compaction->getSummaryTokens(),
            'compacted_message_count' => $this->compaction->getCompactedMessageCount(),
            'created_at' => new DateTimeResource($this->compaction->getCreatedAt()),
        ];

        if ($this->includeSummary) {
            $data['summary'] = $this->compaction->getSummaryText();
        }

        return $data;
    }
}
