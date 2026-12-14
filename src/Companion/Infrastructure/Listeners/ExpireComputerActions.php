<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Listeners;

use Companion\Infrastructure\CompanionStore;
use Cron\Domain\Events\CronEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Gives up the computer's actions nobody finished in time, at every cron run, and rings the person of each Chat turn
 * parked on one: the page that has it open resumes the turn on « no answer » instead of waiting forever.
 *
 * Idempotent and bounded: each action is given up once, at most CompanionStore::EXPIRE_BATCH per run; a missed run
 * leaves the rest to the next one, and a page reading a parked action gives it up on the spot too.
 */
final class ExpireComputerActions
{
    public function __construct(private CompanionStore $store, private LoggerInterface $logger)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        try {
            $this->store->expireStale();
        } catch (Throwable $th) {
            // Unrelated scheduled work goes on; the next run tries again.
            $this->logger->warning('Computers: the actions nobody finished could not be given up.', ['exception' => $th]);
        }
    }
}
