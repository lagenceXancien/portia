<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Override;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/** The signal of an installation without an event server: subscribers find out by their periodic check. */
final class NullSignal implements SignalInterface
{
    #[Override]
    public function ring(Channel $channel, SignalKind $kind): void
    {
    }

    #[Override]
    public function disconnect(Subject $subject): void
    {
    }
}
