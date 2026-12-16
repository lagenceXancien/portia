<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

final readonly class ContextBudget
{
    public function __construct(
        public int $contextWindow,
        public int $maxOutputTokens,
        public int $effectiveInputBudget,
        public int $autoCompactThreshold,
        public int $criticalCompactThreshold,
        public int $recentKeepTokens,
        public int $minRecentMessages = 4,
    ) {
    }
}
