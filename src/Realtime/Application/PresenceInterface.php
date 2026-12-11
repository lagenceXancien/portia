<?php

declare(strict_types=1);

namespace Realtime\Application;

use Realtime\Domain\Channel;

/**
 * Who listens right now: asked of the event server when the application needs to know, never kept.
 *
 * It never fails and never waits long. An event server that is off, away or refusing answers "nobody":
 * a subscriber then looks absent, which is the safe side.
 */
interface PresenceInterface
{
    /** True when at least one connection hears this channel now. */
    public function isPresent(Channel $channel): bool;
}
