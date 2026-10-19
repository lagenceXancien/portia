<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionSchedule;
use PHPUnit\Framework\TestCase;
final class MissionScheduleTest extends TestCase
{
    public function testMissingHourShiftsOnlyTheAffectedOccurrence(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $before = new \DateTimeImmutable('2026-03-28 02:30:00', $zone);
        $next = MissionSchedule::next($before->getTimestamp(), 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-03-29 03:30', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i'));
        $after = MissionSchedule::next($next, 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-03-30 02:30', (new \DateTimeImmutable('@' . $after))->setTimezone($zone)->format('Y-m-d H:i'));
    }
    public function testWorkingDaysSkipTheWeekendAtTheSameClockTime(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $friday = new \DateTimeImmutable('2026-10-02 09:00:00', $zone);
        $next = MissionSchedule::next($friday->getTimestamp(), 86400, 'Europe/Paris', '09:00:00', [1, 2, 3, 4, 5]);
        self::assertSame('2026-10-05 09:00 Mon', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i D'));
    }
    public function testRepeatedHourHasOneDailyOccurrence(): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $before = new \DateTimeImmutable('2026-10-24 02:30:00', $zone);
        $next = MissionSchedule::next($before->getTimestamp(), 86400, 'Europe/Paris', '02:30:00');
        $after = MissionSchedule::next($next, 86400, 'Europe/Paris', '02:30:00');
        self::assertSame('2026-10-25 02:30', (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i'));
        self::assertSame('2026-10-26 02:30', (new \DateTimeImmutable('@' . $after))->setTimezone($zone)->format('Y-m-d H:i'));
    }
}
