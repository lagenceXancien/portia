<?php

declare(strict_types=1);

namespace Watch\Application\CommandHandlers;

use DateTimeImmutable;
use LogicException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Watch\Application\Commands\RunWatchCommand;
use Watch\Application\Services\WatchQuotaExceededException;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunDispatcherInterface;
use Watch\Domain\Entities\WatchRunEntity;

final class RunWatchCommandHandler
{
    public function __construct(
        private WatchRunAdmissionServiceInterface $admission,
        private WatchRunDispatcherInterface $dispatcher,
        private WatchFeatureGate $feature,
    ) {
    }

    public function handle(RunWatchCommand $command): WatchRunEntity
    {
        $this->feature->assertEnabled(
            $command->watch->getWorkspace(),
        );

        $key = $this->idempotencyKey($command);
        $workflowId = 'watch-run-' . substr(hash('sha256', $key), 0, 32);

        $admission = $this->admission->admit(
            $command->watch,
            $key,
            $command->trigger,
            $workflowId,
        );
        if ($admission->isQuotaBlocked()) {
            throw new WatchQuotaExceededException(
                'monthly_provider_credit_cap',
                $admission->required,
                $admission->remaining,
                $admission->resetsAt,
            );
        }
        $run = $admission->run
            ?? throw new LogicException('Watch admission returned no run.');
        if (!$admission->shouldLaunch) {
            return $run;
        }

        return $this->launch($run);
    }

    private function idempotencyKey(RunWatchCommand $command): string
    {
        $requestKey = trim((string) $command->idempotencyKey);
        if ($requestKey === '') {
            $requestKey = (string) new Id();
        }

        return sprintf(
            '%s:%s:%s',
            $command->trigger,
            $command->watch->getId(),
            hash('sha256', $requestKey),
        );
    }

    private function launch(WatchRunEntity $run): WatchRunEntity
    {
        if (!$this->dispatcher->launch($run, new DateTimeImmutable())) {
            throw new RuntimeException('Watch workflow launch is pending recovery.');
        }
        return $run;
    }
}
