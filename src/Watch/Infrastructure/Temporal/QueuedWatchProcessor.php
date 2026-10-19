<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Watch\Infrastructure\Temporal\Execute\QueuedWatchBatchRunner;

final class QueuedWatchProcessor
{
    public function __construct(
        private EntityManagerInterface $em,
        private QueuedWatchBatchRunner $runner,
        private WatchFeatureGate $feature,
        private LoggerInterface $logger,
        #[\Easy\Container\Attributes\Inject('config.dirs.watch_workflows')]
        private string $lockDirectory = __DIR__ . '/../../../../var/watch-workflows',
    ) {}

    public function hasPending(): bool
    {
        return $this->em->getRepository(WatchRunEntity::class)->findOneBy([
            'status' => [WatchRunStatus::LAUNCHING, WatchRunStatus::RUNNING],
            'quota.status' => WatchRunEntity::QUOTA_RESERVED,
        ]) !== null;
    }

    public function process(): void
    {
        $deadline = microtime(true) + 30;
        $runs = $this->em->getRepository(WatchRunEntity::class)->findBy([
            'status' => [WatchRunStatus::LAUNCHING, WatchRunStatus::RUNNING],
            'quota.status' => WatchRunEntity::QUOTA_RESERVED,
        ], ['createdAt' => 'ASC'], 5);
        foreach ($runs as $run) {
            if (microtime(true) >= $deadline) { break; }
            $path = $this->lockDirectory;
            if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
                throw new \RuntimeException('Watch queue lock directory is unavailable.');
            }
            $lock = fopen($path . '/queued-' . $run->getId() . '.lock', 'c');
            if ($lock === false) { throw new \RuntimeException('Watch queue lock is unavailable.'); }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) { continue; }
                $this->em->refresh($run);
                if ($run->getCompletedAt() !== null) { continue; }
                if (!$this->feature->isEnabledFor($run->getWatch()->getWorkspace())) {
                    $run->addError('watch_feature_disabled', 'The Watch module is no longer available for this workspace.', false)
                        ->complete(WatchRunStatus::FAILED, ['provider_credits' => $run->getProviderCreditsCommitted() + $run->getProviderCreditsReserved()]);
                    $this->em->flush();
                    continue;
                }
                $this->runner->advance($run);
                $this->em->flush();
            } catch (\Throwable $error) {
                $this->logger->warning('watch_queued_stage_interrupted', [
                    'run_id' => (string) $run->getId(),
                    'stage' => $run->getStage(),
                    'error_type' => $error::class,
                ]);
                if (!$this->em->isOpen()) { throw $error; }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
