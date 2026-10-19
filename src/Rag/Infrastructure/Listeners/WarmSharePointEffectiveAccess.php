<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Rag\Application\Security\SharePointAccessWarmupService;

final readonly class WarmSharePointEffectiveAccess
{
    public function __construct(private SharePointAccessWarmupService $warmup)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->warmup->warm((int) (env('SHAREPOINT_ACCESS_WARMUP_BATCH') ?: 20));
        } catch (\Throwable) {
            // A failed warm-up cannot stop unrelated scheduled work. Search
            // remains fail-closed because only fresh ALLOW decisions qualify.
        }
    }
}
