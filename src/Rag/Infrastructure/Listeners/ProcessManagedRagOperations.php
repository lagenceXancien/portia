<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Psr\Log\LoggerInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Application\Services\ManagedRagReconciliationService;
use Throwable;

final readonly class ProcessManagedRagOperations
{
    public function __construct(
        private ManagedRagReconciliationService $reconciliation,
        private ?LoggerInterface $logger = null,
        private ?ManagedRagIngestionService $ingestion = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        // The dispatcher runs every cron listener in one loop: an exception
        // here used to skip the listeners after it, billing included.
        try {
            if ($this->reconciliation->isGloballyEnabled()) {
                // Delete intents only: reconcileAll() below sends them.
                $this->ingestion?->removeWithdrawn();
            }
            $this->reconciliation->reconcileAll();
        } catch (Throwable $error) {
            $this->logger?->error('managed_rag_reconciliation_failed', ['error_class' => $error::class]);
        }
    }
}
