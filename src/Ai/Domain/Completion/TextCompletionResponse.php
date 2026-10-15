<?php

declare(strict_types=1);

namespace Ai\Domain\Completion;

use Billing\Domain\ValueObjects\CreditCount;

class TextCompletionResponse
{
    /**
     * @param string $text The generated text, already trimmed of surrounding
     *                     whitespace but otherwise untouched.
     * @param CreditCount $cost What the call cost. Zero when the workspace
     *                          brought its own key, or when the caller's
     *                          feature is configured as free of charge.
     */
    public function __construct(
        public readonly string $text,
        public readonly CreditCount $cost,
    ) {}
}
