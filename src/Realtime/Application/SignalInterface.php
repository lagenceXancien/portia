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
 * It never fails and never waits long. A signal that is lost is not sent again: what it announced stays
 * in the database.
 */
interface SignalInterface
{
    /** False when the event server did not take the signal: it is not sent again. */
    public function ring(Channel $channel, SignalKind $kind): bool;

    /**
     * Closes every connection of the subscriber, which is told not to come back with the same credentials.
     * False when the event server did not take it: the connections then last until they are next asked
     * about (ConnectionProxy::TTL), unless the caller tries again.
     *
     * Only a caller that has committed is told so. Through AfterCommitSignal, in a web request, the answer
     * is always true: the disconnection leaves after the response, and one that is not taken is logged.
     */
    public function disconnect(Subject $subject): bool;
}
