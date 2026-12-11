<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Billing\Application\Services\WorkspaceCreditMonitor;
use Cron\Domain\Events\CronEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Periodically checks workspace credit balances (self-throttled every 15 minutes)
 * so owners are warned proactively before automations stall (PR E).
 */
final class CheckWorkspaceCredits
{
    public function __construct(
        private WorkspaceCreditMonitor $monitor,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->monitor->sweepAll(200, 30.0);
        } catch (Throwable $error) {
            $this->logger?->error('CheckWorkspaceCredits failed: ' . $error->getMessage());
        }
    }
}
