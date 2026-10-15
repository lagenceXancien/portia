<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;

final readonly class WatchScheduler
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchRunAdmissionServiceInterface $admission,
        private WatchRunDispatcherInterface $dispatcher,
        private WatchFeatureGate $feature,
    ) {
    }

    public function dispatchDue(int $limit = 1000, ?DateTimeImmutable $now = null): WatchSchedulerResult
    {
        $now ??= new DateTimeImmutable();
        $limit = max(1, min($limit, 1000));
        $outcomes = $this->recoverInterrupted($now, $limit);
        $examined = count($outcomes);

        foreach ($this->watches->dueActive($limit) as $watch) {
            ++$examined;
            $outcomes[] = $this->dispatchWatch($watch, $now);
        }
        if ($examined > 0) {
            $this->watches->flush();
        }

        return $this->result($examined, $outcomes);
    }

    /** @return list<WatchDispatchOutcome> */
    private function recoverInterrupted(DateTimeImmutable $now, int $limit): array
    {
        $outcomes = [];
        foreach ($this->admission->recoverExpiredReservations($now, $limit) as $run) {
            if (!$this->feature->isEnabledFor($run->getWatch()->getWorkspace())) {
                $this->reschedule($run->getWatch(), $now);
                $outcomes[] = $this->featureDisabledOutcome($run->getWatch());
                continue;
            }
            $admission = $this->admission->admit(
                $run->getWatch(),
                $run->getIdempotencyKey(),
                $run->getTrigger(),
                $run->getWorkflowId() ?? 'watch-run-' . $run->getId(),
                $now,
            );
            $outcomes[] = $this->outcome($run->getWatch(), $admission, $now);
        }
        return $outcomes;
    }

    private function dispatchWatch(WatchEntity $watch, DateTimeImmutable $now): WatchDispatchOutcome
    {
        if (!$this->feature->isEnabledFor($watch->getWorkspace())) {
            $this->reschedule($watch, $now);
            return $this->featureDisabledOutcome($watch);
        }

        $scheduledAt = $watch->getNextRunAt() ?? $now;
        $idempotencyKey = 'scheduled:' . $scheduledAt->format('Y-m-d\TH:i:sP');
        $workflowId = 'watch-' . $watch->getId() . '-' . substr(hash('sha256', $idempotencyKey), 0, 20);
        try {
            $admission = $this->admission->admit(
                $watch,
                $idempotencyKey,
                'scheduled',
                $workflowId,
                $now,
            );
        } catch (WatchInvalidConfigurationException) {
            $watch->recordFailure(
                'watch_invalid_configuration',
                'Watch provider configuration is invalid.',
                $now,
            );
            $this->reschedule($watch, $now);
            return new WatchDispatchOutcome(
                failed: 1,
                errorCode: 'watch_invalid_configuration',
                watchId: (string) $watch->getId(),
            );
        }
        return $this->outcome($watch, $admission, $now);
    }

    private function outcome(
        WatchEntity $watch,
        WatchRunAdmissionResult $admission,
        DateTimeImmutable $now,
    ): WatchDispatchOutcome {
        if ($admission->isQuotaBlocked()) {
            $watch->reschedule(
                $admission->resetsAt ?? $now->modify('first day of next month midnight'),
            );
            return new WatchDispatchOutcome(
                quotaBlocked: 1,
                errorCode: 'monthly_provider_credit_cap',
                watchId: (string) $watch->getId(),
            );
        }
        if (!$admission->shouldLaunch || $admission->run === null) {
            $this->reschedule($watch, $now);
            return new WatchDispatchOutcome(duplicates: 1, watchId: (string) $watch->getId());
        }
        if ($this->dispatcher->launch($admission->run, $now)) {
            return new WatchDispatchOutcome(started: 1, watchId: (string) $watch->getId());
        }
        return new WatchDispatchOutcome(
            failed: 1,
            errorCode: 'workflow_start_failed',
            watchId: (string) $watch->getId(),
        );
    }

    private function reschedule(WatchEntity $watch, DateTimeImmutable $now): void
    {
        $watch->reschedule($now->modify('+' . max(1, $watch->getFrequencyMinutes()) . ' minutes'));
    }

    private function featureDisabledOutcome(
        WatchEntity $watch,
    ): WatchDispatchOutcome {
        return new WatchDispatchOutcome(
            errorCode: 'watch_feature_disabled',
            watchId: (string) $watch->getId(),
        );
    }

    /**
     * @param list<WatchDispatchOutcome> $outcomes
     */
    private function result(int $examined, array $outcomes): WatchSchedulerResult
    {
        $started = $duplicates = $failed = $quotaBlocked = 0;
        $errors = [];
        foreach ($outcomes as $outcome) {
            $started += $outcome->started;
            $duplicates += $outcome->duplicates;
            $failed += $outcome->failed;
            $quotaBlocked += $outcome->quotaBlocked;
            if ($outcome->errorCode !== null) {
                $errors[] = ['watch_id' => $outcome->watchId, 'code' => $outcome->errorCode];
            }
        }
        return new WatchSchedulerResult(
            $examined,
            $started,
            $duplicates,
            $failed,
            $errors,
            $quotaBlocked,
        );
    }
}
