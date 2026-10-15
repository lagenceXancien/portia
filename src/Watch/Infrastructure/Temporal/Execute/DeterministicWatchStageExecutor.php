<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;

final class DeterministicWatchStageExecutor implements WatchPipelineStageExecutorInterface
{
    /** @var list<string> */
    private array $calls = [];

    public function __construct(
        private ?string $failureStage = null,
        private int $delayMilliseconds = 0,
    ) {
    }

    public function execute(string $stage, WatchStageState $state): WatchStageState
    {
        $this->calls[] = $stage;
        if ($this->delayMilliseconds > 0) {
            usleep(min(5000, $this->delayMilliseconds) * 1000);
        }
        if ($this->failureStage === $stage) {
            throw new RuntimeException('Injected deterministic stage failure.');
        }
        $errors = $stage === WatchPipelineStage::FAIL
            ? [['stage' => $stage, 'code' => 'workflow_failed', 'retryable' => true]]
            : [];
        $usage = ['requests' => 1];
        if ($stage === WatchPipelineStage::COLLECT) {
            $usage['provider_credits'] = 1;
        }

        return $state->complete(
            $stage,
            ['artifact:' . hash('sha256', $state->idempotencyKey . ':' . $stage)],
            [$stage => 1],
            $usage,
            $errors,
        );
    }

    /** @return list<string> */
    public function calls(): array
    {
        return $this->calls;
    }
}
