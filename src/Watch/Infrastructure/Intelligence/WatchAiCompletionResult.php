<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

final readonly class WatchAiCompletionResult
{
    public function __construct(
        public string $content,
        public float $credits,
    ) {
    }
}
