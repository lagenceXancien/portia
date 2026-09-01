<?php

declare(strict_types=1);

namespace Progression\Domain\Exceptions;

use RuntimeException;
use Progression\Domain\ValueObjects\CoachGenerationReason;

class CoachSessionGenerationFailedException extends RuntimeException
{
    public function __construct(
        private CoachGenerationReason $reason,
        string $message = '',
        private array $diagnostics = []
    ) {
        parent::__construct($message !== '' ? $message : $reason->value);
    }

    public function reason(): CoachGenerationReason
    {
        return $this->reason;
    }

    /**
     * @return array<string,mixed>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }
}
