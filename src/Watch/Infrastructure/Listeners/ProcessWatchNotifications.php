<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Listeners;

use Easy\Container\Attributes\Inject;
use Watch\Application\Services\WatchDigestScheduler;
use Watch\Application\Services\WatchNotificationService;

final class ProcessWatchNotifications
{
    private bool $enabled;

    public function __construct(
        private WatchDigestScheduler $digests,
        private WatchNotificationService $notifications,
        #[Inject('option.features.tools.web_monitor.is_enabled')]
        mixed $enabled = null,
    ) {
        $this->enabled = (bool) ($enabled ?? false);
    }

    public function __invoke(): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->notifications->retryFailed(1000);
        $this->digests->processDue(limit: 1000);
    }
}
