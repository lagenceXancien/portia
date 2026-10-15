<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

final readonly class SharePointImportWorkflowResult
{
    public function __construct(
        public string $state,
        public ?string $retryAt = null,
    ) {}

    public function isTerminal(): bool
    {
        return in_array($this->state, ['succeeded', 'failed', 'cancelled'], true);
    }
}
