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

    /** @var array<string, Closure(): bool> */
    private array $rings = [];

    /** @var array<string, Closure(): bool> */
    private array $disconnections = [];

    public function __construct(private SignalInterface $signal)
    {
    }

    /** True while the signal is held: what became of it is not known yet. */
    public function ring(Channel $channel, SignalKind $kind): bool
    {
        $signal = fn (): bool => $this->signal->ring($channel, $kind);
        if (!$this->holding) {
            return $signal();
        }

        // The same signal asked twice in a request rings once.
        $this->rings[$channel->name() . ' ' . $kind->value] = $signal;
        return true;
    }

    /** True while the disconnection is held: what became of it is not known yet. */
    public function disconnect(Subject $subject): bool
    {
        $signal = fn (): bool => $this->signal->disconnect($subject);
        if (!$this->holding) {
            return $signal();
        }

        $this->disconnections[$subject->user()] = $signal;
        return true;
    }

    /** The front controller holds every signal until it knows what became of the request's changes. */
    public function hold(): void
    {
        $this->holding = true;
    }

    /**
     * What became of the request: its changes are committed unless it answers with an error. $release
     * closes the response first, so that whoever made the request never waits for the event server.
     *
     * @param null|Closure(): mixed $release
     */
    public function settle(int $status, ?Closure $release = null): void
    {
        if ($status >= 400) {
            $this->discarded();
            return;
        }

        if ($release !== null && ($this->rings !== [] || $this->disconnections !== [])) {
            $release();
        }
        $this->committed();
    }

    public function committed(): void
    {
        [$rings, $disconnections] = [$this->rings, $this->disconnections];
        $this->discarded();

        // Someone who lost a right is cut off before anything else, whatever becomes of the rest.
        foreach ($disconnections as $disconnection) {
            $disconnection();
        }

        foreach ($rings as $ring) {
            if (!$ring()) {
                // An event server that does not answer would make every other ring wait as long.
                return;
            }
        }
    }

    public function discarded(): void
    {
        $this->rings = [];
        $this->disconnections = [];
    }
}
