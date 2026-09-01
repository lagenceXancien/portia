<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final readonly class GenerationRun
{
    public function __construct(
        public string $id,
        public string $status,
        public ?string $messageId = null,
    ) {
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed' && $this->messageId !== null;
    }

    public function isTerminal(): bool
    {
        return $this->isCompleted()
            || in_array($this->status, ['failed', 'cancelled'], true);
    }
}
