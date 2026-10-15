<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

final readonly class WatchAnalysisResult
{
    /** @param list<WatchClaimCandidate> $claims */
    public function __construct(
        public array $claims,
        public int $requests = 1,
        public float $credits = 0.0,
        public string $promptVersion = 'watch-extract-v1',
        public string $schemaVersion = 'watch-signal-v1',
    ) {
    }
}
