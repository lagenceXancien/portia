<?php

declare(strict_types=1);

namespace Presentation\Services;

/**
 * The time the process engine reads (28/12): the real one, or the one of a trial, moved on to the next deadline
 * instead of being waited for.
 */
final class ProcessClock
{
    private static int $ahead = 0;

    public static function now(): int
    {
        return time() + self::$ahead;
    }

    /** How many seconds the trial is ahead of the real time. */
    public static function ahead(): int
    {
        return self::$ahead;
    }

    /** The trial goes to this time; it never goes back. */
    public static function goTo(int $time): void
    {
        self::$ahead += max(0, $time - self::now());
    }

    /** Whatever happens in the trial, the time is the real one again after it. */
    public static function trial(callable $work): mixed
    {
        $before = self::$ahead;
        self::$ahead = 0;
        try {
            return $work();
        } finally {
            self::$ahead = $before;
        }
    }
}
