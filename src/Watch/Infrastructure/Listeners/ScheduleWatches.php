<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Listeners;

use Easy\Container\Attributes\Inject;
use Watch\Application\Services\WatchScheduler;

final class ScheduleWatches
{
    private bool $enabled;

    public function __construct(
        private WatchScheduler $scheduler,
        #[Inject('option.features.tools.web_monitor.is_enabled')]
        mixed $enabled = null,
        private ?\Watch\Infrastructure\Temporal\QueuedWatchProcessor $queued = null,
    ) {
        $this->enabled = (bool) ($enabled ?? false);
    }

    public function __invoke(): void
    {
        if (!$this->enabled) {
            return;
        }
        $queued = strtolower((string) env('WATCH_ORCHESTRATOR', 'local')) === 'queued';
        if (!$queued || !$this->queued?->hasPending()) {
            $this->scheduler->dispatchDue($queued ? 5 : 1000);
        }
        if ($queued) {
            if ($this->queued === null) { throw new \RuntimeException('Watch queue processor is unavailable.'); }
            $this->queued->process();
        }
    }
}
