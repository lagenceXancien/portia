<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;

final class WatchStageContext
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchRunRepositoryInterface $runs,
        private WatchPipelineArtifactStore $artifacts,
    ) {
    }

    /** @return array{WatchEntity,WatchRunEntity} */
    public function entities(WatchStageState $state): array
    {
        $watch = $this->watches->find(new Id($state->watchId));
        $run = $this->runs->find(new Id($state->runId));
        if ($watch === null || $run === null) {
            throw new RuntimeException('Watch run context was not found.');
        }
        if (!$run->getWatch()->getId()->equals($watch->getId())) {
            throw new RuntimeException('Watch run context was not found.');
        }

        return [$watch, $run];
    }

    public function flushRuns(): void
    {
        $this->runs->flush();
    }

    public function artifactExists(WatchStageState $state, string $stage): bool
    {
        return $this->artifacts->exists($state->runId, $stage);
    }

    /** @return array<string,mixed> */
    public function artifact(WatchStageState $state, string $stage): array
    {
        return $this->artifacts->get($state->runId, $stage);
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,int> $counts
     * @param array<string,int|float> $usage
     * @param list<array{stage:string,code:string,retryable:bool}> $errors
     */
    public function complete(
        WatchStageState $state,
        string $stage,
        array $payload = [],
        array $counts = [],
        array $usage = [],
        array $errors = [],
    ): WatchStageState {
        $payload['_counts'] = $counts;
        $payload['_usage'] = $usage;
        $payload['_errors'] = $errors;
        $reference = $this->artifacts->put($state->runId, $stage, $payload);

        return $state->complete($stage, [$reference], $counts, $usage, $errors);
    }

    public function restore(
        WatchStageState $state,
        string $stage,
    ): WatchStageState {
        $payload = $this->artifacts->get($state->runId, $stage);
        $counts = is_array($payload['_counts'] ?? null) ? $payload['_counts'] : [];
        $usage = is_array($payload['_usage'] ?? null) ? $payload['_usage'] : [];
        $errors = is_array($payload['_errors'] ?? null) ? $payload['_errors'] : [];
        /** @var array<string,int> $counts */
        /** @var array<string,int|float> $usage */
        /** @var list<array{stage:string,code:string,retryable:bool}> $errors */

        return $state->complete(
            $stage,
            [$this->artifacts->key($state->runId, $stage)],
            $counts,
            $usage,
            $errors,
        );
    }

    /** @return list<array<string,mixed>> */
    public function rows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }
}
