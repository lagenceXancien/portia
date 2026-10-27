<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Microsoft\Application\SharePoint\SharePointBindingFollower;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Each cron tick, SharePoint is asked about a few bound folders (AX Brain and SharePoint, lot 7).
 *
 * @SuppressWarnings(PHPMD.UnusedFormalParameter) the cron hands its event to every listener
 */
final class FollowSharePointChanges
{
    public function __construct(
        private SharePointBindingFollower $follower,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->follower->followBatch((int) (env('SHAREPOINT_FOLLOW_BATCH') ?: 50));
        } catch (Throwable $error) {
            // A failed follow-up cannot stop the cron listeners that come after it.
            $this->logger?->error('sharepoint_follow_batch_failed', ['error_class' => $error::class]);
        }
    }
}
