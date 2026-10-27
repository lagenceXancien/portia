<?php
declare(strict_types=1);
namespace AgentWork\Application;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
/** Day/week schedules keep their local clock time across daylight-saving changes. */
final class MissionSchedule
{
    /** The run after $previous by the rhythm a routine's trigger keeps, monthly and quarterly included (27/10). */
    public static function following(array $trigger, int $previous): int
    {
        return self::next(
            $previous,
            (int) $trigger['interval_seconds'],
            $trigger['timezone'] ?? 'UTC',
            $trigger['wall_time'] ?? null,
            $trigger['days'] ?? null,
            $trigger['month'] ?? null,
        );
    }

    /**
     * @param list<int>|null $days ISO weekdays a daily schedule may land on (1 = Monday), e.g. the working days.
     * @param array{every:int,day:int}|null $month monthly (every 1) or quarterly (every 3): its day, 0 = the last
     */
    public static function next(
        int $previous,
        int $interval,
        string $timezone,
        ?string $wallTime = null,
        ?array $days = null,
        ?array $month = null,
    ): int {
        if ($month !== null) {
            $zone = new DateTimeZone($timezone);
            $local = (new DateTimeImmutable('@' . $previous))->setTimezone($zone);

            return self::monthly($local, $month, $wallTime ?? $local->format('H:i:s'), $zone, false);
        }
        if ($interval >= 86400 && $interval % 86400 === 0) {
            $zone = new \DateTimeZone($timezone);
            $local = (new \DateTimeImmutable('@' . $previous))->setTimezone($zone);
            $clock = $wallTime ?? $local->format('H:i:s');
            if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $clock)) { throw new \InvalidArgumentException('Invalid schedule clock'); }
            $day = $local->setTime(12, 0)->add(new \DateInterval('P' . intdiv($interval, 86400) . 'D'));
            // A weekday list only narrows a daily rhythm: skip to the next allowed day.
            for ($i = 0; $days !== null && $days !== [] && $i < 7 && !in_array((int) $day->format('N'), $days, true); $i++) { $day = $day->modify('+1 day'); }
            // PHP normalizes a nonexistent wall time by the actual DST gap.
            // Persisting the original clock prevents this adjustment from drifting subsequent days.
            return (new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $clock, $zone))->getTimestamp();
        }
        return $previous + $interval;
    }

    /**
     * The first monthly or quarterly date after $from (or at it, when $inclusive), at the local clock time.
     * A quarter is a calendar one (trou n°11): day N of January, April, July, October; day 0, the quarter's last day.
     *
     * @param array{every:int,day:int} $month
     */
    public static function monthly(
        DateTimeImmutable $from,
        array $month,
        string $clock,
        DateTimeZone $zone,
        bool $inclusive,
    ): int {
        $first = $from->setTimezone($zone)->modify('first day of this month')->setTime(12, 0);
        for ($i = 0; $i <= 12; $i++) {
            $candidate = $first->modify('+' . $i . ' months');
            $monthNumber = (int) $candidate->format('n');
            // A quarter's day N falls in its first month; its last day closes it: March, June, September, December.
            $quarterMonth = $month['day'] === 0 ? $monthNumber % 3 === 0 : ($monthNumber - 1) % 3 === 0;
            if ($month['every'] === 3 && !$quarterMonth) {
                continue;
            }
            $last = (int) $candidate->format('t');
            $day = $month['day'] === 0 ? $last : min($month['day'], $last);
            $date = $candidate->format('Y-m-') . sprintf('%02d', $day);
            $candidateAt = new DateTimeImmutable($date . ' ' . $clock, $zone);
            if ($candidateAt > $from || ($inclusive && $candidateAt == $from)) {
                return $candidateAt->getTimestamp();
            }
        }

        throw new LogicException('No monthly date within a year');
    }
}
