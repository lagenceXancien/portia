<?php

declare(strict_types=1);

namespace Realtime\Application;

use Closure;
use Realtime\Domain\Channel;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

/**
 * The signal of the request handlers: they do not flush, so what they ask for leaves once the request's
 * changes are committed, and is dropped when they are not. Outside a web request nothing is held: the
 * caller has flushed.
 */
final class AfterCommitSignal implements SignalInterface
{
    private bool $holding = false;

    /** @var array<string, Closure(): void> */
    private array $pending = [];

    public function __construct(private SignalInterface $signal)
    {
    }

    public function ring(Channel $channel, SignalKind $kind): void
    {
        $this->send(
            'ring ' . $channel->name() . ' ' . $kind->value,
            fn () => $this->signal->ring($channel, $kind),
        );
    }

    public function disconnect(Subject $subject): void
    {
        $this->send('disconnect ' . $subject->user(), fn () => $this->signal->disconnect($subject));
    }

    /** The front controller holds every signal until it knows what became of the request's changes. */
    public function hold(): void
    {
        $this->holding = true;
    }

    public function committed(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $signal) {
            $signal();
        }
    }

    public function discarded(): void
    {
        $this->pending = [];
    }

    /** @param Closure(): void $signal */
    private function send(string $key, Closure $signal): void
    {
        if (!$this->holding) {
            $signal();
            return;
        }

        // The same signal asked twice in a request rings once.
        $this->pending[$key] = $signal;
    }
}
