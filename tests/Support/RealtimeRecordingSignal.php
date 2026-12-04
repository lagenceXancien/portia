<?php

declare(strict_types=1);

namespace Tests\Support;

use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/** Keeps what was really sent, in order. */
final class RealtimeRecordingSignal implements SignalInterface
{
    /** @var list<string> */
    public array $sent = [];

    public function ring(Channel $channel, SignalKind $kind): void
    {
        $this->sent[] = 'ring ' . $channel->name() . ' ' . $kind->value;
    }

    public function disconnect(Subject $subject): void
    {
        $this->sent[] = 'disconnect ' . $subject->user();
    }
}
