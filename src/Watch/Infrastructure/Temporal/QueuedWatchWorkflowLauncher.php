<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use Doctrine\ORM\EntityManagerInterface;
use Watch\Application\Services\WatchWorkflowLauncherInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;

/** The database is the queue; HTTP requests never execute provider calls. */
final class QueuedWatchWorkflowLauncher implements WatchWorkflowLauncherInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        #[\Easy\Container\Attributes\Inject('config.dirs.watch_workflows')]
        private string $lockDirectory = __DIR__ . '/../../../../var/watch-workflows',
    ) {}

    public function hasStarted(string $workflowId): bool
    {
        return $this->find($workflowId) !== null;
    }

    public function isRunning(string $workflowId): bool
    {
        $run = $this->find($workflowId);
        // A queued run remains owned by cron even between two batches.
        return $run !== null && $run->getCompletedAt() === null;
    }

    public function start(WatchEntity $watch, WatchRunEntity $run): string
    {
        $run->beginLaunch();
        $this->em->flush();
        return $run->getWorkflowId() ?? 'watch-run-' . $run->getId();
    }

    public function cancel(string $workflowId): void
    {
        $run = $this->find($workflowId);
        if ($run === null || $run->getCompletedAt() !== null) { return; }
        $directory = $this->lockDirectory;
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('Watch queue lock directory is unavailable.');
        }
        $lock = fopen($directory . '/queued-' . $run->getId() . '.lock', 'c');
        if ($lock === false) { throw new \RuntimeException('Watch queue lock is unavailable.'); }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('The current watch stage is still running. Retry cancellation.');
            }
            $this->em->refresh($run);
            if ($run->getCompletedAt() === null) {
                $run->complete(\Watch\Domain\ValueObjects\WatchRunStatus::CANCELLED, [
                    'provider_credits' => $run->getProviderCreditsCommitted() + $run->getProviderCreditsReserved(),
                ]);
                $this->em->flush();
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function find(string $workflowId): ?WatchRunEntity
    {
        return $this->em->getRepository(WatchRunEntity::class)->findOneBy(['workflowId' => $workflowId]);
    }
}
