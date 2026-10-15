<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use DomainException;
use LogicException;
use RuntimeException;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\ValueObjects\WatchRunStatus;

final readonly class WatchFailedRunService
{
    public function __construct(
        private WatchRunAdmissionServiceInterface $admission,
        private WatchRunDispatcherInterface $dispatcher,
        private WatchFeatureGate $feature,
    ) {
    }

    public function retry(WatchRunEntity $failed, ?DateTimeImmutable $now = null): WatchRunEntity
    {
        $this->feature->assertEnabled($failed->getWatch()->getWorkspace());

        if (!in_array($failed->getStatus(), [WatchRunStatus::FAILED, WatchRunStatus::PARTIAL], true)) {
            throw new DomainException('Only failed or partial watch runs can be retried.');
        }
        if (!$this->hasRetryableError($failed)) {
            throw new DomainException('This watch run has no retryable error.');
        }
        $now ??= new DateTimeImmutable();
        $key = sprintf('retry:%s:%s', $failed->getId(), $now->format('Y-m-d\TH:i'));
        $workflowId = 'watch-retry-' . $failed->getId() . '-' . substr(hash('sha256', $key), 0, 16);

        $admission = $this->admission->admit(
            $failed->getWatch(),
            $key,
            'admin_retry',
            $workflowId,
            $now,
        );
        if ($admission->isQuotaBlocked()) {
            throw new WatchQuotaExceededException(
                'monthly_provider_credit_cap',
                $admission->required,
                $admission->remaining,
                $admission->resetsAt,
            );
        }
        $retry = $admission->run
            ?? throw new LogicException('Watch admission returned no retry run.');
        if (!$admission->shouldLaunch) {
            return $retry;
        }

        return $this->launch($retry);
    }

    private function launch(WatchRunEntity $retry): WatchRunEntity
    {
        if (!$this->dispatcher->launch($retry, new DateTimeImmutable())) {
            throw new RuntimeException('The retry workflow launch is pending recovery.');
        }
        return $retry;
    }

    private function hasRetryableError(WatchRunEntity $run): bool
    {
        foreach ($run->getErrors() as $error) {
            if ($error['retryable']) {
                return true;
            }
        }
        return false;
    }
}
