<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use DateTimeImmutable;
use RuntimeException;
use Watch\Application\Services\WatchWorkflowAlreadyStartedException;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchInput;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchResult;
use Watch\Infrastructure\Temporal\Execute\LocalWatchWorkflowRunner;

final class LocalWatchWorkflowLauncher implements WatchWorkflowLauncherInterface
{
    /** @var array<string,ExecuteWatchResult> */
    private array $results = [];

    /** @var array<string,true> */
    private array $running = [];

    public function __construct(
        private LocalWatchWorkflowRunner $runner,
        #[\Easy\Container\Attributes\Inject('config.dirs.watch_workflows')]
        private string $lockDirectory = __DIR__ . '/../../../../var/watch-workflows',
    )
    {
    }

    public function hasStarted(string $workflowId): bool
    {
        return isset($this->running[$workflowId])
            || isset($this->results[$workflowId])
            || is_file($this->lockPath($workflowId));
    }

    public function isRunning(string $workflowId): bool
    {
        if (isset($this->running[$workflowId])) {
            return true;
        }
        $path = $this->lockPath($workflowId);
        if (!is_file($path)) {
            return false;
        }
        $handle = fopen($path, 'r+');
        if ($handle === false) {
            throw new RuntimeException('Cannot inspect local watch execution.');
        }
        $acquired = flock($handle, LOCK_EX | LOCK_NB);
        if ($acquired) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return !$acquired;
    }

    public function start(WatchEntity $watch, WatchRunEntity $run): string
    {
        $workflowId = $run->getWorkflowId() ?? 'watch-run-' . $run->getId();
        if (isset($this->results[$workflowId])) {
            return $workflowId;
        }
        $path = $this->lockPath($workflowId);
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0770, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create local watch execution directory.');
        }
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Cannot lock local watch execution.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new WatchWorkflowAlreadyStartedException();
        }
        $this->running[$workflowId] = true;
        try {
            $result = $this->runner->run(new ExecuteWatchInput(
                (string) $watch->getId(),
                (string) $run->getId(),
                $run->getIdempotencyKey(),
                (new DateTimeImmutable())->format(DATE_ATOM),
            ));
        } finally {
            unset($this->running[$workflowId]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->results[$workflowId] = $result;
        $this->applyResultWhenExecutorDidNotPersist($watch, $run, $result);

        return $workflowId;
    }

    public function cancel(string $workflowId): void
    {
        unset($this->running[$workflowId]);
        unset($this->results[$workflowId]);
    }

    public function result(string $workflowId): ?ExecuteWatchResult
    {
        return $this->results[$workflowId] ?? null;
    }

    private function lockPath(string $workflowId): string
    {
        return $this->lockDirectory . '/' . hash('sha256', $workflowId) . '.lock';
    }

    private function applyResultWhenExecutorDidNotPersist(
        WatchEntity $watch,
        WatchRunEntity $run,
        ExecuteWatchResult $result,
    ): void {
        $terminal = [
            WatchRunStatus::PARTIAL,
            WatchRunStatus::SUCCEEDED,
            WatchRunStatus::FAILED,
            WatchRunStatus::CANCELLED,
        ];
        if (in_array($run->getStatus(), $terminal, true)) {
            return;
        }

        $lastStage = $result->completedStages === []
            ? 'unknown'
            : $result->completedStages[array_key_last($result->completedStages)];
        $run->start()->progress(
            $lastStage,
            (int) ($result->counts['documents_discovered'] ?? 0),
            (int) ($result->counts['documents_collected'] ?? 0),
            (int) ($result->counts['signals_created'] ?? 0),
        );
        foreach ($result->errors as $error) {
            $run->addError(
                $error['code'],
                'A watch workflow stage did not complete.',
                $error['retryable'],
            );
        }

        $status = $this->status($result->status);
        $run->complete($status, $result->usage);
        if ($status === WatchRunStatus::SUCCEEDED) {
            $watch->recordSuccess();
            return;
        }
        if ($status === WatchRunStatus::PARTIAL) {
            $watch->recordPartial();
            return;
        }

        $watch->recordFailure(
            'workflow_' . $status->value,
            'The watch workflow did not complete successfully.',
        );
    }

    private function status(string $value): WatchRunStatus
    {
        return match ($value) {
            'partial' => WatchRunStatus::PARTIAL,
            'succeeded' => WatchRunStatus::SUCCEEDED,
            'cancelled' => WatchRunStatus::CANCELLED,
            default => WatchRunStatus::FAILED,
        };
    }
}
