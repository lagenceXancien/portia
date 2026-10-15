<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;

final readonly class TranscriptionGenerationResult
{
    public function __construct(
        public Model $model,
        public string $text,
        public CreditCount $cost,
    ) {
    }
}
