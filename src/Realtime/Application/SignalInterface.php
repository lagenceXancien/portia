<?php

declare(strict_types=1);

namespace Realtime\Application;

use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/**
 * The doorbell of the application. The database is the only truth: a signal tells a subscriber to come
 * and read it, and carries nothing else.
 *
 * Call it once the change is committed: a subscriber that arrives before the commit finds nothing. In a
 * request handler, which does not flush, ask for AfterCommitSignal instead.
 *
 * It never fails and never waits long. A signal that is lost is caught up by the periodic check every
 * subscriber keeps.
 */
interface SignalInterface
{
    public function ring(Channel $channel, SignalKind $kind): void;

    /** Closes every connection of the subscriber, which is told not to come back with the same credentials. */
    public function disconnect(Subject $subject): void;
}
