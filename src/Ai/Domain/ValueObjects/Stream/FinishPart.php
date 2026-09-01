<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class FinishPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $status,
        public readonly string $runId,
        public readonly string $conversationId,
        public readonly ?string $messageId,
        public readonly bool $persisted,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'finish';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'status' => $this->status,
            'run_id' => $this->runId,
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'persisted' => $this->persisted,
        ];
    }
}
