<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Override;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/**
 * The signal of an installation without an event server: subscribers find out by their periodic check.
 * Nobody is connected, so nothing is ever lost.
 */
final class NullSignal implements SignalInterface
{
    #[Override]
    public function ring(Channel $channel, SignalKind $kind): bool
    {
        return true;
    }

    #[Override]
    public function disconnect(Subject $subject): bool
    {
        return true;
    }
}
