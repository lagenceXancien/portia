<?php
declare(strict_types=1);
namespace AgentWork\Application;
/** Day/week schedules keep their local clock time across daylight-saving changes. */
final class MissionSchedule
{
    /**
     * @param list<int>|null $days ISO weekdays a daily schedule may land on (1 = Monday), e.g. the working days.
     */
    public static function next(int $previous, int $interval, string $timezone, ?string $wallTime = null, ?array $days = null): int
    {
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
}
