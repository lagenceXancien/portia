<?php

declare(strict_types=1);

namespace Cron\Domain\Events;

use Ai\Infrastructure\Listeners\BackfillMessageParts;
use Ai\Infrastructure\Listeners\PurgeExpiredLibraryItems;
use Cron\Infrastructure\Listeners\CalculateMRR;
use Ai\Infrastructure\Listeners\CheckWebMonitors;
use Cron\Infrastructure\Listeners\EndCancelledSubscriptions;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use Cron\Infrastructure\Listeners\PruneCache;
use Cron\Infrastructure\Listeners\PruneSecurityRateLimits;
use Cron\Infrastructure\Listeners\ProcessPrivacyErasureRequests;
use Cron\Infrastructure\Listeners\RenewSubscriptions;
use Cron\Infrastructure\Listeners\ReleaseExpiredCreditReservations;
use Cron\Infrastructure\Listeners\SaveLastRun;
use Cron\Infrastructure\Listeners\SweepLumaTemporaryInputs;
use Easy\EventDispatcher\Attributes\Listener;
use Easy\EventDispatcher\Priority;

#[Listener(RenewSubscriptions::class)]
#[Listener(EndCancelledSubscriptions::class)]
#[Listener(CalculateMRR::class)]
#[Listener(CheckWebMonitors::class)]
#[Listener(EndFailedGenerations::class)]
#[Listener(PruneCache::class)]
#[Listener(PruneSecurityRateLimits::class)]
#[Listener(ProcessPrivacyErasureRequests::class)]
#[Listener(PurgeExpiredLibraryItems::class)]
#[Listener(BackfillMessageParts::class)]
#[Listener(ReleaseExpiredCreditReservations::class)]
#[Listener(SweepLumaTemporaryInputs::class)]
#[Listener(SaveLastRun::class, Priority::LOW)]
class CronEvent
{
}
