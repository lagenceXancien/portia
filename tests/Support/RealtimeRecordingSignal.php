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

    /** False: an event server that takes nothing. */
    public bool $taken = true;

    public function ring(Channel $channel, SignalKind $kind): bool
    {
        $this->sent[] = 'ring ' . $channel->name() . ' ' . $kind->value;

        return $this->taken;
    }

    public function disconnect(Subject $subject): bool
    {
        $this->sent[] = 'disconnect ' . $subject->user();

        return $this->taken;
    }
}
