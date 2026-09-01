<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Billing\Domain\ValueObjects\CreditCount;

final class WorkFolderContextIndexResult
{
    public function __construct(
        public readonly string $status,
        public readonly int $blockCount,
        public readonly int $changedCount,
        public readonly int $removedCount,
        public readonly CreditCount $cost,
        public readonly int $errorCount = 0,
    ) {
    }
}
