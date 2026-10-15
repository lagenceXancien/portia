<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Throwable;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchRunStatus;

final readonly class WatchRunRecoveryService
{
    public function __construct(
        private WatchQuotaTransactionInterface $transaction,
        private WatchRunRepositoryInterface $runs,
        private WatchRunQuotaStoreInterface $quotaStore,
        private WatchWorkflowLauncherInterface $workflowLauncher,
    ) {
    }

    /** @return list<WatchRunEntity> */
    public function recover(DateTimeImmutable $now, int $limit): array
    {
        $recoverable = [];
        foreach ($this->quotaStore->expiredReservations($now, $limit) as $run) {
            $pending = $this->transaction->forWatch(
                $run->getWatch(),
                fn(): ?WatchRunEntity => $this->recoverLocked($run, $now),
                $run,
            );
            if ($pending !== null) {
                $recoverable[] = $pending;
            }
        }
        return $recoverable;
    }

    private function recoverLocked(WatchRunEntity $run, DateTimeImmutable $now): ?WatchRunEntity
    {
        if ($run->getStatus() === WatchRunStatus::PENDING && $run->getStartedAt() === null) {
            $run->releaseQuota($now);
            $this->runs->flush();
            return $run;
        }
        if ($run->getStatus() === WatchRunStatus::LAUNCHING) {
            return $this->recoverLaunching($run, $now);
        }
        if ($run->getCompletedAt() !== null) {
            $run->settleQuota((float) ($run->getUsage()['provider_credits'] ?? 0), $now);
            $this->runs->flush();
            return null;
        }
        $workflowId = $run->getWorkflowId() ?? 'watch-run-' . $run->getId();
        try {
            if ($this->workflowLauncher->isRunning($workflowId)) {
                $this->extendReservation($run, $now);
                return null;
            }
        } catch (Throwable) {
            $this->extendReservation($run, $now);
            return null;
        }
        $this->settleConservatively($run, $now);
        $run->addError(
            'workflow_interrupted',
            'The execution was interrupted. Start a new run to retry.',
            true,
        )->complete(WatchRunStatus::FAILED, [
            'provider_credits' => $run->getProviderCreditsCommitted(),
        ]);
        $run->getWatch()->recordFailure(
            'workflow_interrupted',
            'The execution was interrupted. Start a new run to retry.',
            $now,
        );
        $this->runs->flush();
        return null;
    }

    private function recoverLaunching(WatchRunEntity $run, DateTimeImmutable $now): ?WatchRunEntity
    {
        $workflowId = $run->getWorkflowId() ?? 'watch-run-' . $run->getId();
        try {
            if (!$this->workflowLauncher->hasStarted($workflowId)) {
                // The durable provider confirms no workflow exists, therefore
                // the old reservation could not have funded external calls.
                $run->releaseQuota($now);
                $this->runs->flush();
                return $run;
            }
            if ($this->workflowLauncher->isRunning($workflowId)) {
                $this->extendReservation($run, $now);
                return null;
            }
        } catch (Throwable) {
            // An unavailable workflow service is ambiguous. Keep the existing
            // budget fenced and retry the probe later; never fail a workflow
            // that could still be active, and never launch a duplicate.
            $this->extendReservation($run, $now);
            return null;
        }

        $this->settleConservatively($run, $now);
        $run->addError(
            'workflow_recovery_ambiguous',
            'Workflow state could not be recovered safely.',
            false,
        )->complete(WatchRunStatus::FAILED, [
            'provider_credits' => $run->getProviderCreditsCommitted(),
        ]);
        $run->getWatch()->recordFailure(
            'workflow_recovery_ambiguous',
            'Workflow state could not be recovered safely.',
            $now,
        );
        $this->runs->flush();
        return null;
    }

    private function extendReservation(WatchRunEntity $run, DateTimeImmutable $now): void
    {
        // Reservation TTL (3h) exceeds Temporal execution timeout (2h), while
        // this explicit fence also handles delayed starts and clock skew.
        $run->setQuotaExpiresAt($now->modify('+3 hours'));
        $this->runs->flush();
    }

    private function settleConservatively(WatchRunEntity $run, DateTimeImmutable $now): void
    {
        $run->settleQuota(
            $run->getProviderCreditsCommitted() + $run->getProviderCreditsReserved(),
            $now,
        );
    }
}
