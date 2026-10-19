<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Exception;
use Throwable;

class InsufficientCreditsException extends Exception
{
    /**
     * Exigence 10 : le message dit combien il en faut et combien il reste.
     * Les deux sont facultatifs ; sans eux, le message reste générique.
     */
    public function __construct(
        string $message = 'Not enough credits for this operation.',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?float $required = null,
        public readonly ?float $available = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forShortfall(float $required, ?float $available): self
    {
        return new self(required: $required, available: $available);
    }
}
