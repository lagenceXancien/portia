<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/**
 * Separates cache-stable system instructions from per-turn dynamic context so
 * prompt caches stay warm across long conversations.
 */
final readonly class SystemContextSplit
{
    /**
     * @param list<string> $staticInstructions
     * @param list<string> $dynamicTurnContext
     */
    public function __construct(
        public array $staticInstructions = [],
        public array $dynamicTurnContext = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return [...$this->staticInstructions, ...$this->dynamicTurnContext];
    }
}
