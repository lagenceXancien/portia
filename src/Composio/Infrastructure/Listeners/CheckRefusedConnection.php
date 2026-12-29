<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Listeners;

use Composio\Domain\Events\ConnectionRefusedEvent;
use Presentation\Services\ConnectorHealthService;
use Psr\Log\LoggerInterface;
use Throwable;

/** The account is looked at now, not at the next round, so that a removed one stops showing « Connected ». */
final class CheckRefusedConnection
{
    public function __construct(
        private ConnectorHealthService $health,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(ConnectionRefusedEvent $event): void
    {
        try {
            $this->health->probeComposioAccount($event->userId, $event->accountId);
        } catch (Throwable $error) {
            $this->logger?->error('CheckRefusedConnection failed: ' . $error->getMessage());
        }
    }
}
