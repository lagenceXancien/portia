<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Microsoft\Application\SharePoint\SharePointSourceSynchronizationService;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class SynchronizeSharePointSources
{
    public function __construct(
        private SharePointSourceScopeRepositoryInterface $sources,
        private SharePointSourceSynchronizationService $sync,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(CronEvent $event): void
    {
        // One failing source must not stop the others nor the cron listeners
        // that run after this one.
        try {
            foreach ($this->sources->listNeedingSync(5) as $source) {
                $this->sync->synchronize($source);
            }
        } catch (Throwable $error) {
            $this->logger?->error('sharepoint_source_sync_failed', ['error_class' => $error::class]);
        }
    }
}
