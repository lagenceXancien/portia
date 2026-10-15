<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * Incremental parser for a text/event-stream body, following the WHATWG
 * interpretation rules: any of CRLF, LF and CR end a line; a blank line
 * dispatches the event; a line starting with a colon is a comment -- which
 * servers send as keep-alives and which must not be mistaken for an error.
 *
 * Fed arbitrary chunks as they arrive off the network, so a line, or a CRLF,
 * may be split across two of them. Memory is bounded by the response's size
 * cap, which the HTTP client enforces before a chunk ever reaches here.
 */
final class SseParser
{
    private string $buffer = '';
    private bool $started = false;

    private string $type = '';
    private string $data = '';
    private bool $hasData = false;

    /** The last event ID seen, kept across events, as the standard says. */
    private ?string $lastEventId = null;

    /** Reconnection delay the server asked for, in milliseconds. */
    private ?int $retry = null;

    /**
     * @param string|null $lastEventId Carried over from the stream this one
     *  resumes, as a browser's EventSource does across reconnections.
     */
    public function __construct(?string $lastEventId = null)
    {
        $this->lastEventId = $lastEventId;
    }

    /**
     * Add bytes; get back every event they complete.
     *
     * @return list<SseEvent>
     */
    public function push(string $chunk): array
    {
        if (!$this->started) {
            $this->started = true;
            // A leading byte-order mark is not part of the first line.
            if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
                $chunk = substr($chunk, 3);
            }
        }

        $this->buffer .= $chunk;
        $events = [];

        while (true) {
            $cr = strpos($this->buffer, "\r");
            $lf = strpos($this->buffer, "\n");

            if ($cr === false && $lf === false) {
                break;
            }

            if ($cr !== false && ($lf === false || $cr < $lf)) {
                if ($cr === strlen($this->buffer) - 1) {
                    // A CR at the very end may be the first half of a CRLF
                    // whose LF is still in flight. Wait for more.
                    break;
                }

                $end = $cr;
                $length = $this->buffer[$cr + 1] === "\n" ? 2 : 1;
            } else {
                $end = $lf;
                $length = 1;
            }

            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + $length);

            $event = $this->line($line);

            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * Signal the end of the stream, and get back any event it completes.
     *
     * A CR held back in case its LF was still in flight can no longer be
     * the start of a CRLF, so it ends its line now -- otherwise an event
     * finished with a bare CR just before the stream closed would be lost.
     * An event still missing its blank line is discarded, as the standard
     * requires: it may be truncated.
     *
     * @return list<SseEvent>
     */
    public function end(): array
    {
        $events = [];

        if (str_ends_with($this->buffer, "\r")) {
            $events = $this->push("\n");
        }

        $this->buffer = '';
        $this->resetEvent();

        return $events;
    }

    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    public function retry(): ?int
    {
        return $this->retry;
    }

    private function line(string $line): ?SseEvent
    {
        if ($line === '') {
            return $this->dispatch();
        }

        if ($line[0] === ':') {
            return null;
        }

        $colon = strpos($line, ':');

        if ($colon === false) {
            $field = $line;
            $value = '';
        } else {
            $field = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);

            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
        }

        switch ($field) {
            case 'event':
                $this->type = $value;
                break;

            case 'data':
                $this->data .= $value . "\n";
                $this->hasData = true;
                break;

            case 'id':
                if (!str_contains($value, "\0")) {
                    $this->lastEventId = $value;
                }
                break;

            case 'retry':
                if ($value !== '' && ctype_digit($value)) {
                    $this->retry = (int) $value;
                }
                break;
        }

        return null;
    }

    private function dispatch(): ?SseEvent
    {
        if (!$this->hasData) {
            // Nothing to deliver, but the event -- and its type -- ends here.
            $this->resetEvent();
            return null;
        }

        $event = new SseEvent(
            $this->type === '' ? 'message' : $this->type,
            substr($this->data, 0, -1),
            $this->lastEventId
        );

        $this->resetEvent();

        return $event;
    }

    private function resetEvent(): void
    {
        $this->type = '';
        $this->data = '';
        $this->hasData = false;
    }
}
