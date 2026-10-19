<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use InvalidArgumentException;

final class WatchStageState
{
    /** @var list<string> */
    public array $completedStages = [];

    /** @var list<string> */
    public array $artifactRefs = [];

    /** @var array<string,int> */
    public array $counts = [];

    /** @var array<string,int|float> */
    public array $usage = [];

    /** @var list<array{stage:string,code:string,retryable:bool}> */
    public array $errors = [];

    public bool $cancelled = false;

    public bool $failed = false;

    public function __construct(
        public readonly string $watchId,
        public readonly string $runId,
        public readonly string $idempotencyKey,
    ) {
    }

    /**
     * @param list<string> $artifactRefs
     * @param array<string,int> $counts
     * @param array<string,int|float> $usage
     * @param list<array{stage:string,code:string,retryable:bool}> $errors
     */
    public function complete(
        string $stage,
        array $artifactRefs = [],
        array $counts = [],
        array $usage = [],
        array $errors = [],
    ): self {
        $known = [...WatchPipelineStage::ORDER, WatchPipelineStage::CANCEL, WatchPipelineStage::FAIL];
        if (!in_array($stage, $known, true)) {
            throw new InvalidArgumentException('Unknown watch pipeline stage.');
        }
        $next = clone $this;
        $next->completedStages = array_values(
            array_unique([...$this->completedStages, $stage]),
        );
        $next->artifactRefs = array_values(
            array_unique([...$this->artifactRefs, ...$artifactRefs]),
        );
        $next->counts = [...$this->counts, ...$counts];
        $next->usage = $this->mergeUsage($usage);
        $next->errors = [...$this->errors, ...$errors];
        $next->cancelled = $stage === WatchPipelineStage::CANCEL
            || $this->cancelled;
        $next->failed = $stage === WatchPipelineStage::FAIL
            || $this->failed;

        return $next;
    }

    public function hasCompleted(string $stage): bool
    {
        return in_array($stage, $this->completedStages, true);
    }

    /** @param array<string,int|float> $usage @return array<string,int|float> */
    private function mergeUsage(array $usage): array
    {
        $merged = $this->usage;
        foreach ($usage as $name => $value) {
            $merged[$name] = ($merged[$name] ?? 0) + $value;
        }
        return $merged;
    }
}
