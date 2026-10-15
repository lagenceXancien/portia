<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

final readonly class WatchRunSummaryResult
{
    /** @param list<string> $followUps questions grounded in the run's signals */
    public function __construct(
        public string $summary,
        public array $followUps = [],
        public float $credits = 0.0,
        public string $promptVersion = '',
        public string $schemaVersion = '',
    ) {
    }
}
