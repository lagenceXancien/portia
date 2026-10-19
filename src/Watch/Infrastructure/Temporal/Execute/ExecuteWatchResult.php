<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

final readonly class ExecuteWatchResult
{
    /**
     * @param list<string> $completedStages
     * @param array<string,int> $counts
     * @param array<string,int|float> $usage
     * @param list<array{stage:string,code:string,retryable:bool}> $errors
     */
    public function __construct(
        public string $watchId,
        public string $runId,
        public string $status,
        public array $completedStages,
        public array $counts,
        public array $usage,
        public array $errors,
    ) {
    }
}
