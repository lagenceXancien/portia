<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Presentation\Services\ConnectorHealthService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Periodically probes active Composio connections in bounded batches (PR D)
 * so expired or revoked accounts raise a deduplicated `Reconnect` task in `Mes tâches`
 * before a workflow fails silently.
 */
final class CheckConnectorHealth
{
    public function __construct(
        private ConnectorHealthService $health,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->health->probeComposioBatch(15, 35.0);
        } catch (Throwable $error) {
            $this->logger?->error('CheckConnectorHealth failed: ' . $error->getMessage());
        }
    }
}
