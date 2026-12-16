<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/**
 * A doorbell that only writes down what it was asked, and, through the probe, what the database held at that very
 * moment: a signal sent before the commit would find nothing there.
 */
final class RecordingSignal implements SignalInterface
{
    /** @var list<array{0: string, 1: string, 2: ?string, 3: mixed}> what, to whom, which kind, what the probe saw */
    public array $calls = [];

    /** @param null|Closure(string): mixed $probe given the identifier of the channel or of the subscriber */
    public function __construct(private ?Closure $probe = null)
    {
    }

    public function ring(Channel $channel, SignalKind $kind): bool
    {
        $this->calls[] = ['ring', $channel->name(), $kind->value, $this->probe?->__invoke($channel->identifier)];

        return true;
    }

    public function disconnect(Subject $subject): bool
    {
        $this->calls[] = ['disconnect', $subject->user(), null, $this->probe?->__invoke($subject->identifier)];

        return true;
    }
}
