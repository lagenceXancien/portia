<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Throwable;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;

final readonly class WatchRunDispatcher implements WatchRunDispatcherInterface
{
    public function __construct(
        private WatchRunRepositoryInterface $runs,
        private WatchWorkflowLauncherInterface $launcher,
    ) {
    }

    public function launch(WatchRunEntity $run, DateTimeImmutable $now): bool
    {
        $watch = $run->getWatch();
        $run->beginLaunch($now);
        $this->runs->flush();
        try {
            $this->launcher->start($watch, $run);
        } catch (WatchWorkflowAlreadyStartedException) {
            return $this->launched($run, $now);
        } catch (Throwable) {
            $run->addError('workflow_start_failed', 'Workflow could not be started.', true)
                ->beginLaunch($now);
            $watch->recordFailure('workflow_start_failed', 'Workflow could not be started.', $now);
            $this->runs->flush();
            return false;
        }

        return $this->launched($run, $now);
    }

    private function launched(WatchRunEntity $run, DateTimeImmutable $now): bool
    {
        $watch = $run->getWatch();
        if ($run->getTrigger() === 'scheduled') {
            $watch->reschedule($now->modify('+' . max(1, $watch->getFrequencyMinutes()) . ' minutes'));
        }
        $this->runs->flush();
        return true;
    }
}
