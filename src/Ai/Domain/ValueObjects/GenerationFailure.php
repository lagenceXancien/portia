<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

/**
 * What the reader needs when a generation stops: which side broke, whether
 * trying again can help, and the key that finds this exact run in the logs.
 */
final class GenerationFailure
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly bool $retryable,
        public readonly ?string $reference = null,
    ) {
    }

    public function withReference(?string $reference): self
    {
        return new self(
            $this->code,
            $this->message,
            $this->retryable,
            $reference,
        );
    }
}
