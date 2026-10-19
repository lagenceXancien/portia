<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Billing\Domain\ValueObjects\CreditCount;

/**
 * Issue d'une passe d'indexation. Calque de WorkFolderContextIndexResult.
 */
final class MemoryIndexResult
{
    public function __construct(
        public readonly string $status,
        public readonly int $total,
        public readonly int $indexed,
        public readonly int $errors,
        public readonly CreditCount $cost,
    ) {
    }

    public static function empty(): self
    {
        return new self('fresh', 0, 0, 0, new CreditCount(0));
    }
}
