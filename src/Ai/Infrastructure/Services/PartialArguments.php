<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

/**
 * What can be read from a tool call's arguments while they are still being
 * written.
 *
 * Providers hand the arguments over as one finished JSON object at the end of
 * the call. For a tool whose argument *is* the payload — Canvas writes a whole
 * document into one — that is far too late for the conversation: the
 * placeholder card has to know what kind of document is coming before the
 * document arrives, or it stands in the wrong shape for the entire write and
 * then jumps.
 *
 * The properties that decide that are short and come first, so they are
 * readable long before the payload behind them is. This reads the top-level
 * properties that have landed whole out of the incomplete text, and reports
 * nothing about the rest: a value still being written is never half-reported.
 *
 * One instance per tool call — it remembers what it has already told the
 * caller about, and answers only when something new lands.
 */
final class PartialArguments
{
    /**
     * Values longer than this are not reported, and reaching one ends the
     * read for good.
     *
     * This describes what is coming; it does not deliver it. The payload
     * follows in the completed call, sending it twice would double what every
     * write costs on the wire, and hunting for the end of a value that is
     * still growing would mean re-reading the whole buffer on every fragment.
     *
     * @var int
     */
    private const MAX_VALUE_LENGTH = 512;

    /**
     * The keys already handed to the caller. Keys only ever accumulate, so the
     * count is enough to know whether a read has anything new to say.
     *
     * @var list<string>
     */
    private array $announced = [];

    /** Set once there is nothing further worth reading. */
    private bool $parked = false;

    /** Set once the caller has been told that, and has nothing more coming. */
    private bool $settled = false;

    /**
     * The arguments so far, or null when there is nothing new to report.
     *
     * Answers once more when it reaches the payload, even with nothing new to
     * add, so that a caller waiting on a property that never came early is told
     * to stop waiting rather than left holding its breath until the call ends.
     * `isDone()` says whether that was the last word.
     *
     * Null once the object is complete: the call itself is next and carries
     * every argument in full, so there is nothing left to trail it with.
     *
     * @param string $json the arguments as far as they have been received
     *
     * @return array<string, string|int|float|bool|null>|null
     */
    public function read(string $json): ?array
    {
        if ($this->settled) {
            return null;
        }

        $values = $this->scan($json);

        if (count($values) <= count($this->announced) && !$this->parked) {
            return null;
        }

        $this->settled = $this->parked;

        if (json_decode($json) !== null) {
            $this->settled = true;
            return null;
        }

        $this->announced = array_keys($values);

        return $values;
    }

    /**
     * Whether the last read was the final one — no further property will be
     * reported for this call.
     */
    public function isDone(): bool
    {
        return $this->settled;
    }

    /**
     * The complete top-level properties of an object that may be cut off
     * anywhere. Nested objects and arrays are stepped over rather than
     * reported — nothing reading this needs them, and they can be any size.
     *
     * @return array<string, string|int|float|bool|null>
     */
    private function scan(string $json): array
    {
        $length = strlen($json);
        $i = 0;
        $values = [];

        $this->skipWhitespace($json, $i, $length);

        if ($i >= $length || $json[$i] !== '{') {
            return $values;
        }

        $i++;

        while (true) {
            $this->skipWhitespace($json, $i, $length);

            if ($i >= $length || $json[$i] === '}') {
                return $values;
            }

            if ($json[$i] === ',') {
                $i++;
                continue;
            }

            if ($json[$i] !== '"') {
                return $values;
            }

            $key = $this->readString($json, $i, $length);

            if ($key === null) {
                return $values;
            }

            $this->skipWhitespace($json, $i, $length);

            if ($i >= $length || $json[$i] !== ':') {
                return $values;
            }

            $i++;
            $this->skipWhitespace($json, $i, $length);

            if ($i >= $length) {
                return $values;
            }

            $char = $json[$i];

            if ($char === '"') {
                $opened = $i;
                $value = $this->readString($json, $i, $length);

                if ($value === null) {
                    // Still being written. Once what has arrived of it is
                    // longer than anything this would report, it is the
                    // payload: stop for good rather than reading the buffer
                    // again from the top on every fragment that follows.
                    if ($length - $opened > self::MAX_VALUE_LENGTH) {
                        $this->parked = true;
                    }

                    return $values;
                }

                // A payload that arrived whole. What follows it belongs to
                // the completed call just the same.
                if ($i - $opened > self::MAX_VALUE_LENGTH) {
                    $this->parked = true;
                    return $values;
                }

                $values[$key] = $value;
                continue;
            }

            if ($char === '{' || $char === '[') {
                if (!$this->skipStructure($json, $i, $length)) {
                    return $values;
                }

                continue;
            }

            $literal = $this->readLiteral($json, $i, $length);

            if ($literal === null) {
                return $values;
            }

            $values[$key] = $literal[0];
        }
    }

    private function skipWhitespace(string $json, int &$i, int $length): void
    {
        while ($i < $length && str_contains(" \n\r\t", $json[$i])) {
            $i++;
        }
    }

    /**
     * The string starting at `$i`, or null when its closing quote has not
     * arrived yet — that is, when it is still being written.
     */
    private function readString(string $json, int &$i, int $length): ?string
    {
        $start = $i;
        $i++;

        while ($i < $length) {
            if ($json[$i] === '\\') {
                $i += 2;
                continue;
            }

            if ($json[$i] === '"') {
                $raw = substr($json, $start, $i - $start + 1);
                $i++;

                $value = json_decode($raw);

                return is_string($value) ? $value : null;
            }

            $i++;
        }

        $i = $start;
        return null;
    }

    /**
     * A number, `true`, `false` or `null`, wrapped so that a null value and an
     * unfinished one are told apart. Complete only once a delimiter follows
     * it: a `1` in the stream may yet become a `12`.
     *
     * @return array{0: int|float|bool|null}|null
     */
    private function readLiteral(string $json, int &$i, int $length): ?array
    {
        $start = $i;

        while ($i < $length && !str_contains(",}] \n\r\t", $json[$i])) {
            $i++;
        }

        if ($i >= $length) {
            $i = $start;
            return null;
        }

        $value = json_decode(substr($json, $start, $i - $start));

        // json_decode answers null for the literal and for nonsense alike.
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        return [$value];
    }

    /**
     * Step over a nested object or array. False when it is not closed yet.
     */
    private function skipStructure(string $json, int &$i, int $length): bool
    {
        $depth = 0;

        while ($i < $length) {
            $char = $json[$i];

            if ($char === '"') {
                if ($this->readString($json, $i, $length) === null) {
                    return false;
                }

                continue;
            }

            if ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;

                if ($depth === 0) {
                    $i++;
                    return true;
                }
            }

            $i++;
        }

        return false;
    }
}
