<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchRunEntity;

interface WatchRunDispatcherInterface
{
    /**
     * Starts a reserved run and persists either the successful dispatch or a
     * safe, retryable failure. Scheduled watches are advanced on success.
     */
    public function launch(WatchRunEntity $run, DateTimeImmutable $now): bool;
}
