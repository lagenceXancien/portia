<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

final readonly class WatchIntelligencePipelineResult
{
    /**
     * @param list<CorroboratedWatchSignal> $signals
     * @param array<string,NormalizedWatchContent> $documents
     */
    public function __construct(
        public array $signals,
        public array $documents,
        public int $aiRequests,
        public float $aiCredits,
    ) {
    }
}
