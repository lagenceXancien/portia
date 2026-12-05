<?php

declare(strict_types=1);

namespace Realtime\Application;

use Closure;
use Psr\Log\LoggerInterface;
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

    public function __construct(private SignalInterface $signal, private LoggerInterface $logger)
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

    /**
     * True while the disconnection is held: what became of it is not known yet, and whoever asked will
     * have gone when it is. A held disconnection the event server does not take is only logged.
     */
    public function disconnect(Subject $subject): bool
    {
        $signal = fn (): bool => $this->signal->disconnect($subject);
        if (!$this->holding) {
            return $signal();
        }

        $this->disconnections[$subject->user()] = $signal;
        return true;
    }

    /** The front controller holds every signal until it settles what became of the request's changes. */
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
        // Work that goes on after the response flushes by itself, as outside a web request: what it
        // asks for leaves at once. Held, it would wait for an outcome that has already come.
        $this->holding = false;

        if ($status >= 400) {
            if ($this->disconnections !== []) {
                // Harmless when nothing was committed. A handler that commits by itself and then fails
                // leaves them connected: it must disconnect through SignalInterface, after its commit.
                $this->logger->warning('Realtime: disconnections were dropped with a request that failed.', [
                    'subscribers' => array_map(strval(...), array_keys($this->disconnections)),
                    'status' => $status,
                ]);
            }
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
        foreach ($disconnections as $subscriber => $disconnection) {
            if (!$disconnection()) {
                $this->logger->warning('Realtime: a subscriber that lost a right stays connected.', [
                    'subscriber' => (string) $subscriber,
                ]);
            }
        }

        foreach ($rings as $ring) {
            if (!$ring()) {
                // Mute or refusing, the event server would most likely treat the next ring the same way,
                // and a mute one makes each of them wait: the others are left to the periodic check.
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
