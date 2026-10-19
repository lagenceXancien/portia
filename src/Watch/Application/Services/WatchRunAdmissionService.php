<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\ValueObjects\WatchRunStatus;

final readonly class WatchRunAdmissionService implements WatchRunAdmissionServiceInterface
{
    public function __construct(
        private WatchQuotaTransactionInterface $transaction,
        private WatchRunRepositoryInterface $runs,
        private WatchRunQuotaStoreInterface $quotaStore,
        private WatchRunCreditEstimatorInterface $estimator,
        private WatchQuotaPolicy $quotas,
        private WatchRunRecoveryService $recovery,
    ) {
    }

    public function admit(
        WatchEntity $watch,
        string $idempotencyKey,
        string $trigger,
        string $workflowId,
        ?DateTimeImmutable $now = null,
    ): WatchRunAdmissionResult {
        $now ??= new DateTimeImmutable();
        try {
            return $this->transaction->forWatch(
                $watch,
                fn(): WatchRunAdmissionResult => $this->admitLocked(
                    $watch,
                    $idempotencyKey,
                    $trigger,
                    $workflowId,
                    $now,
                ),
            );
        } catch (UniqueConstraintViolationException $error) {
            if (!$this->isIdempotencyViolation($error)) {
                throw $error;
            }
            $existing = $this->runs->findByIdempotencyKey($watch, $idempotencyKey);
            if ($existing === null) {
                throw $error;
            }
            return $this->existingResult($existing);
        }
    }

    /**
     * Releases runs that never started and settles the estimate for runs that
     * may already have contacted a provider.
     *
     * @return list<WatchRunEntity> Pending runs that can safely be re-admitted.
     */
    public function recoverExpiredReservations(
        ?DateTimeImmutable $now = null,
        int $limit = 100,
    ): array {
        return $this->recovery->recover($now ?? new DateTimeImmutable(), $limit);
    }

    private function admitLocked(
        WatchEntity $watch,
        string $idempotencyKey,
        string $trigger,
        string $workflowId,
        DateTimeImmutable $now,
    ): WatchRunAdmissionResult {
        $existing = $this->runs->findByIdempotencyKey($watch, $idempotencyKey);
        if ($existing !== null && $this->mustReuse($existing, $now)) {
            return $this->existingResult($existing);
        }
        $recovering = $existing !== null;
        if ($recovering) {
            $existing->releaseQuota($now);
            $this->runs->flush();
        }

        $required = $this->estimator->estimateMaximumCredits($watch);
        $periodStart = $this->quotas->periodStart($now);
        $remaining = $this->remainingCredits($watch, $periodStart);
        if ($remaining !== null && $required > $remaining) {
            return new WatchRunAdmissionResult(
                WatchRunAdmissionResult::QUOTA_BLOCKED,
                $existing,
                required: $required,
                remaining: $remaining,
                resetsAt: $periodStart->modify('first day of next month midnight'),
            );
        }

        $run = $existing ?? new WatchRunEntity($watch, $idempotencyKey, $trigger, $workflowId);
        $run->reserveQuota(
            $required,
            $periodStart,
            $now->modify('+3 hours'),
        );
        if ($existing === null) {
            $this->runs->add($run);
        }
        $this->runs->flush();

        return new WatchRunAdmissionResult(
            $recovering ? WatchRunAdmissionResult::EXISTING : WatchRunAdmissionResult::CREATED,
            $run,
            launchDirective: WatchRunAdmissionResult::LAUNCH,
            required: $required,
            remaining: $remaining === null ? null : $remaining - $required,
        );
    }

    private function mustReuse(WatchRunEntity $run, DateTimeImmutable $now): bool
    {
        if (
            $run->getStatus() === WatchRunStatus::LAUNCHING
            && $run->getQuotaStatus() === WatchRunEntity::QUOTA_RELEASED
        ) {
            return false;
        }
        if ($run->getStatus() !== WatchRunStatus::PENDING) {
            return true;
        }
        $expiresAt = $run->getQuotaExpiresAt();
        return $run->getQuotaStatus() === WatchRunEntity::QUOTA_RESERVED
            && ($expiresAt === null || $expiresAt > $now);
    }

    private function existingResult(WatchRunEntity $run): WatchRunAdmissionResult
    {
        $launchDirective = in_array(
            $run->getStatus(),
            [WatchRunStatus::PENDING, WatchRunStatus::LAUNCHING],
            true,
        ) ? WatchRunAdmissionResult::LAUNCH : WatchRunAdmissionResult::SKIP;

        return new WatchRunAdmissionResult(
            WatchRunAdmissionResult::EXISTING,
            $run,
            $launchDirective,
        );
    }

    private function remainingCredits(
        WatchEntity $watch,
        DateTimeImmutable $periodStart,
    ): ?float {
        $cap = $this->quotas->monthlyProviderCreditCap($watch->getWorkspace());
        if ($cap === null) {
            return null;
        }
        $usage = $this->quotaStore->usageForPeriod($periodStart, $watch->getWorkspace());
        return max(0.0, $cap - $usage['reserved'] - $usage['committed']);
    }

    private function isIdempotencyViolation(UniqueConstraintViolationException $error): bool
    {
        $message = strtolower($error->getMessage());

        return str_contains($message, 'uniq_watch_run_idempotency')
            || str_contains($message, 'watch_run.watch_id, watch_run.idempotency_key');
    }
}
