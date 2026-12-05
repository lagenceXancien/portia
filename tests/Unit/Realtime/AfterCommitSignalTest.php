<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Realtime\Application\AfterCommitSignal;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use Stringable;
use Tests\Support\RealtimeRecordingSignal;

final class AfterCommitSignalTest extends TestCase
{
    private RealtimeRecordingSignal $sent;
    private AfterCommitSignal $signal;

    /** @var list<array{level: mixed, context: array<mixed>}> */
    private array $logs = [];

    /** @var list<string> The sentence of each line of the log. */
    private array $sentences = [];

    protected function setUp(): void
    {
        $logger = new class ($this->logs, $this->sentences) extends AbstractLogger {
            /**
             * @param list<array{level: mixed, context: array<mixed>}> $logs
             * @param list<string> $sentences
             */
            public function __construct(private array &$logs, private array &$sentences)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = ['level' => $level, 'context' => $context];
                $this->sentences[] = (string) $message;
            }
        };

        $this->sent = new RealtimeRecordingSignal();
        $this->signal = new AfterCommitSignal($this->sent, $logger);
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

        self::assertSame(['disconnect device:pc-1', 'ring device:pc-1 jobs'], $this->sent->sent);
    }

    public function testOutsideAWebRequestTheCallerKnowsWhetherTheEventServerTookTheSignal(): void
    {
        self::assertTrue($this->signal->ring($this->device('pc-1'), SignalKind::Jobs));
        self::assertTrue($this->signal->disconnect(new Subject('device', 'pc-1')));

        $this->sent->taken = false;

        self::assertFalse($this->signal->ring($this->device('pc-1'), SignalKind::Jobs));
        self::assertFalse($this->signal->disconnect(new Subject('device', 'pc-1')));
    }

    public function testAHeldSignalIsNotYetLost(): void
    {
        $this->sent->taken = false;
        $this->signal->hold();

        self::assertTrue($this->signal->ring($this->device('pc-1'), SignalKind::Jobs));
        self::assertTrue($this->signal->disconnect(new Subject('device', 'pc-1')));
    }

    /** @dataProvider answersThatCommit */
    public function testARequestThatAnswersWithoutAnErrorAnnouncesItsChanges(int $status): void
    {
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);

        $this->signal->settle($status);

        self::assertSame(['ring device:pc-1 jobs'], $this->sent->sent);
    }

    /** @return iterable<string, array{int}> */
    public static function answersThatCommit(): iterable
    {
        yield 'ok' => [200];
        yield 'no content' => [204];
        yield 'redirect' => [302];
        yield 'last status before the errors' => [399];
    }

    /** @dataProvider answersThatDiscard */
    public function testARequestThatAnswersWithAnErrorAnnouncesNothingNotEvenLater(int $status): void
    {
        $released = 0;
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->disconnect(new Subject('device', 'pc-1'));

        $this->signal->settle($status, function () use (&$released): void {
            ++$released;
        });
        $this->signal->committed();

        self::assertSame([], $this->sent->sent);
        self::assertSame(0, $released);
    }

    /**
     * @dataProvider answersThatCommit
     * @dataProvider answersThatDiscard
     */
    public function testWorkThatGoesOnAfterTheResponseIsNoLongerHeld(int $status): void
    {
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Policy);
        $this->signal->settle($status);
        $this->sent->sent = [];

        // The request is settled: whoever rings now has flushed by itself, and nothing will settle again.
        $rung = $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $disconnected = $this->signal->disconnect(new Subject('device', 'pc-2'));

        self::assertSame(['ring device:pc-1 jobs', 'disconnect device:pc-2'], $this->sent->sent);
        self::assertTrue($rung);
        self::assertTrue($disconnected);

        $this->sent->taken = false;

        self::assertFalse(
            $this->signal->ring($this->device('pc-1'), SignalKind::Jobs),
            'Whoever rings after the response is told when the event server did not take the ring.',
        );
    }

    /** @return iterable<string, array{int}> */
    public static function answersThatDiscard(): iterable
    {
        yield 'first error status' => [400];
        yield 'forbidden' => [403];
        yield 'validation' => [422];
        yield 'server error' => [500];
    }

    public function testWhoeverMadeTheRequestIsAnsweredBeforeTheEventServerIsCalled(): void
    {
        $order = [];
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);

        $this->signal->settle(200, function () use (&$order): void {
            $order[] = 'response closed, sent so far: ' . count($this->sent->sent);
        });

        self::assertSame(['response closed, sent so far: 0'], $order);
        self::assertSame(['ring device:pc-1 jobs'], $this->sent->sent);
    }

    public function testADisconnectionAloneAlsoClosesTheResponseFirst(): void
    {
        $order = [];
        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'pc-1'));

        $this->signal->settle(200, function () use (&$order): void {
            $order[] = 'response closed, sent so far: ' . count($this->sent->sent);
        });

        self::assertSame(['response closed, sent so far: 0'], $order);
        self::assertSame(['disconnect device:pc-1'], $this->sent->sent);
    }

    public function testARequestWithNothingToAnnounceIsLeftAlone(): void
    {
        $released = 0;
        $this->signal->hold();

        $this->signal->settle(200, function () use (&$released): void {
            ++$released;
        });

        self::assertSame(0, $released);
        self::assertSame([], $this->sent->sent);
    }

    public function testAnEventServerThatDoesNotAnswerIsAskedOnceNotOncePerRing(): void
    {
        $this->sent->taken = false;
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->ring($this->device('pc-2'), SignalKind::Jobs);
        $this->signal->ring($this->device('pc-3'), SignalKind::Jobs);

        $this->signal->committed();

        self::assertSame(['ring device:pc-1 jobs'], $this->sent->sent);
    }

    public function testEveryoneWhoLostARightIsCutOffEvenWhenTheEventServerDoesNotAnswer(): void
    {
        $this->sent->taken = false;
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->disconnect(new Subject('device', 'pc-2'));

        $this->signal->committed();

        self::assertSame(
            ['disconnect device:pc-1', 'disconnect device:pc-2', 'ring device:pc-1 jobs'],
            $this->sent->sent,
        );
    }

    public function testWhoStaysConnectedAfterLosingARightIsWrittenDownSinceNobodyIsLeftToTell(): void
    {
        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->disconnect(new Subject('user', '42'));
        $this->signal->settle(200);

        self::assertSame([], $this->logs, 'Taken by the event server: nothing to write down.');

        $this->sent->taken = false;
        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->disconnect(new Subject('user', '42'));
        $this->signal->settle(200);

        self::assertSame(
            [
                ['level' => 'warning', 'context' => ['subscriber' => 'device:pc-1']],
                ['level' => 'warning', 'context' => ['subscriber' => 'user:42']],
            ],
            $this->logs,
        );
        self::assertSame(
            array_fill(0, 2, 'Realtime: a subscriber that lost a right stays connected.'),
            $this->sentences,
        );
    }

    /** @dataProvider answersThatDiscard */
    public function testADisconnectionDroppedWithAFailedRequestLeavesATraceARingDoesNot(int $status): void
    {
        $this->signal->hold();
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);
        $this->signal->settle($status);

        self::assertSame([], $this->logs);

        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->disconnect(new Subject('device', 'pc-2'));
        $this->signal->settle($status);

        self::assertSame(
            [[
                'level' => 'warning',
                'context' => ['subscribers' => ['device:pc-1', 'device:pc-2'], 'status' => $status],
            ]],
            $this->logs,
        );
        self::assertSame(['Realtime: disconnections were dropped with a request that failed.'], $this->sentences);
        self::assertSame([], $this->sent->sent);
    }

    public function testTheSameDisconnectionAskedSeveralTimesInARequestIsSentOnce(): void
    {
        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->disconnect(new Subject('device', 'pc-1'));

        $this->signal->committed();

        self::assertSame(['disconnect device:pc-1'], $this->sent->sent);
    }

    public function testTwoSubscribersWhoseNamesDifferOnlyByCaseAreBothCutOff(): void
    {
        $this->signal->hold();
        $this->signal->disconnect(new Subject('device', 'Pc-1'));
        $this->signal->disconnect(new Subject('device', 'pc-1'));
        $this->signal->ring($this->device('Pc-1'), SignalKind::Jobs);
        $this->signal->ring($this->device('pc-1'), SignalKind::Jobs);

        $this->signal->committed();

        self::assertSame(
            ['disconnect device:Pc-1', 'disconnect device:pc-1', 'ring device:Pc-1 jobs', 'ring device:pc-1 jobs'],
            $this->sent->sent,
        );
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

    public function testTwoThingsOfDifferentFamiliesThatShareAKeyBothRing(): void
    {
        $this->signal->hold();

        $this->signal->ring($this->device('42'), SignalKind::Jobs);
        $this->signal->ring(new Channel(ChannelNamespace::User, '42'), SignalKind::Jobs);
        $this->signal->committed();

        self::assertSame(['ring device:42 jobs', 'ring user:42 jobs'], $this->sent->sent);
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
