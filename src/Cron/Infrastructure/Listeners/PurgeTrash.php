<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Access\Application\Services\TrashPurge;
use Cron\Domain\Events\CronEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Empties the trash of what is past its 30 days. The runbook asked for a daily `app:access:purge-trash` that no
 * server ever scheduled: nothing ever left the trash (26/11). The purge date is indexed, so every run may ask.
 */
class PurgeTrash
{
    public function __construct(
        private TrashPurge $purge,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->purge->due();
        } catch (Throwable $e) {
            // Rolled back whole: the next run tries again.
            $this->logger?->error('access_trash_purge_failed', ['error' => $e->getMessage()]);
        }
    }
}
