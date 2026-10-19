<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use DateTimeImmutable;
use Temporal\Client\WorkflowClientInterface;
use Temporal\Exception\Client\WorkflowExecutionAlreadyStartedException;
use Temporal\Exception\Client\WorkflowNotFoundException;
use Temporal\Workflow\WorkflowExecutionStatus;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Application\Services\WatchWorkflowAlreadyStartedException;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchInput;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchWorkflowInterface;

final class TemporalWatchWorkflowLauncher implements WatchWorkflowLauncherInterface
{
    private TemporalWatchWorkflowOptionsFactory $options;

    public function __construct(
        private WorkflowClientInterface $client,
        ?TemporalWatchWorkflowOptionsFactory $options = null,
    ) {
        $this->options = $options
            ?? new TemporalWatchWorkflowOptionsFactory();
    }

    public function hasStarted(string $workflowId): bool
    {
        try {
            $this->client->newUntypedRunningWorkflowStub($workflowId)->describe();
            return true;
        } catch (WorkflowNotFoundException) {
            return false;
        }
    }

    public function isRunning(string $workflowId): bool
    {
        try {
            return $this->client
                ->newUntypedRunningWorkflowStub($workflowId)
                ->describe()
                ->info
                ->status === WorkflowExecutionStatus::Running;
        } catch (WorkflowNotFoundException) {
            return false;
        }
    }

    public function start(WatchEntity $watch, WatchRunEntity $run): string
    {
        $workflowId = $run->getWorkflowId() ?? 'watch-run-' . $run->getId();
        $stub = $this->client->newWorkflowStub(
            ExecuteWatchWorkflowInterface::class,
            $this->options->create($workflowId),
        );
        try {
            $this->client->start($stub, new ExecuteWatchInput(
                (string) $watch->getId(),
                (string) $run->getId(),
                $run->getIdempotencyKey(),
                (new DateTimeImmutable())->format(DATE_ATOM),
            ));
        } catch (WorkflowExecutionAlreadyStartedException $error) {
            throw new WatchWorkflowAlreadyStartedException(
                'The watch workflow has already started.',
                previous: $error,
            );
        }
        return $workflowId;
    }

    public function cancel(string $workflowId): void
    {
        $this->client->newUntypedRunningWorkflowStub($workflowId)
            ->signal('Avatawork.Watch.ExecuteV1.Cancel');
    }
}
