<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use LogicException;

/**
 * @property-read string $id
 */
final readonly class GenerationRun
{
    private string $runId;

    public function __construct(
        string $runId,
        public string $status,
        public ?string $messageId = null,
    ) {
        $this->runId = $runId;
    }

    public function __get(string $name): string
    {
        if ($name === 'id') {
            return $this->runId;
        }

        throw new LogicException(sprintf('Unknown generation run property "%s".', $name));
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
