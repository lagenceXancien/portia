<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Billing\Domain\ValueObjects\CreditCount;

final class WorkFolderContextRetrievalResult
{
    /**
     * @param array<int,array<string,mixed>> $blocks
     */
    public function __construct(
        public readonly array $blocks,
        public readonly int $candidateCount,
        public readonly int $returnedCount,
        public readonly int $omittedCount,
        public readonly int $budgetTokens,
        public readonly string $indexStatus,
        public readonly CreditCount $cost,
    ) {
    }
}
