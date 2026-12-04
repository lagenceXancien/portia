<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use PHPUnit\Framework\TestCase;
use Realtime\Application\AfterCommitSignal;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use Tests\Support\RealtimeRecordingSignal;

final class AfterCommitSignalTest extends TestCase
{
    private RealtimeRecordingSignal $sent;
    private AfterCommitSignal $signal;

    protected function setUp(): void
    {
        $this->sent = new RealtimeRecordingSignal();
        $this->signal = new AfterCommitSignal($this->sent);
    }

    public function testOutsideAWebRequestASignalLeavesAtOnce(): void
    {
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->disconnect(new Subject('device', 'pc-1'));

        self::assertSame(['ring device:pc-1 jobs', 'disconnect device:pc-1'], $this->sent->sent);
    }

    public function testInAWebRequestNothingLeavesBeforeTheChangesAreCommitted(): void
    {
        $this->signal->hold();

        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->disconnect(new Subject('device', 'pc-1'));

        self::assertSame([], $this->sent->sent);

        $this->signal->committed();

        self::assertSame(['ring device:pc-1 jobs', 'disconnect device:pc-1'], $this->sent->sent);
    }

    public function testChangesThatWereDiscardedAreNeverAnnounced(): void
    {
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);

        $this->signal->discarded();
        $this->signal->committed();

        self::assertSame([], $this->sent->sent);
    }

    public function testTheSameSignalAskedSeveralTimesInARequestRingsOnce(): void
    {
        $this->signal->hold();

        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->ring($this->device('pc-1'), SignalKind::Policy);
        $this->signal->ring($this->device('pc-2'), SignalKind::Jobs);
        $this->signal->committed();

        self::assertSame(
            ['ring device:pc-1 jobs', 'ring device:pc-1 policy', 'ring device:pc-2 jobs'],
            $this->sent->sent,
        );
    }

    public function testASignalIsSentOnlyOnce(): void
    {
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);

        $this->signal->committed();
        $this->signal->committed();

        self::assertSame(['ring device:pc-1 jobs'], $this->sent->sent);
    }

    private function device(string $identifier): Channel
    {
        return new Channel(ChannelNamespace::Device, $identifier);
    }
}
