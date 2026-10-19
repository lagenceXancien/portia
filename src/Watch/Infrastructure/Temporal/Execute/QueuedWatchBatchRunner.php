<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Infrastructure\Providers\WatchProviderAccountEmptyException;

/** Restores committed artifacts, then executes at most one new stage. */
final class QueuedWatchBatchRunner
{
    public function __construct(
        private WatchStageContext $context,
        private WatchPipelineStageExecutorInterface $executor,
    ) {}

    public function advance(WatchRunEntity $run): void
    {
        if ($run->getCompletedAt() !== null) { return; }
        $state = new WatchStageState((string) $run->getWatch()->getId(), (string) $run->getId(), $run->getIdempotencyKey());
        foreach (WatchPipelineStage::ORDER as $stage) {
            if ($this->context->artifactExists($state, $stage)) {
                try {
                    $state = $this->context->restore($state, $stage);
                } catch (\Throwable) {
                    $run->addError('queued_checkpoint_unavailable', 'The saved result can’t be read back. Check the storage before running again.', true)
                        ->complete(WatchRunStatus::FAILED, ['provider_credits' => $run->getProviderCreditsCommitted() + $run->getProviderCreditsReserved()]);
                    $this->context->flushRuns();
                    return;
                }
                continue;
            }
            $attempts = $run->queuedStageAttempts($stage);
            if ($attempts >= 3) {
                $run->addError('queued_stage_retry_exhausted', 'This step was interrupted three times. Run the watch again after checking.', true);
                // Interrupted external calls may have consumed the reserved budget.
                $run->complete(WatchRunStatus::FAILED, ['provider_credits' => $run->getProviderCreditsCommitted() + $run->getProviderCreditsReserved()]);
                $run->getWatch()->recordFailure('queued_stage_retry_exhausted', 'The watch couldn’t finish a step after three attempts.');
                $this->context->flushRuns();
                return;
            }
            // Persist before an external call: a hard process kill is counted too.
            $run->beginQueuedStage($stage);
            $run->start()->progress($stage);
            $run->setQuotaExpiresAt(new \DateTimeImmutable('+3 hours'));
            $this->context->flushRuns();
            try {
                $this->executor->execute($stage, $state);
            } catch (WatchProviderAccountEmptyException) {
                // Retrying cannot help until an admin tops the account up (the provider alert told them).
                $run->addError('provider_account_empty', 'The page reading service has no credits left. An administrator must top it up, then run the watch again.', true)
                    ->complete(WatchRunStatus::FAILED, ['provider_credits' => $run->getProviderCreditsCommitted()]);
                $run->getWatch()->recordFailure('provider_account_empty', 'The page reading service has no credits left: an administrator must top it up.');
                $this->context->flushRuns();
            }
            return;
        }
    }
}
