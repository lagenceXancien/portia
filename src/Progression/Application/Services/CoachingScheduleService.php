<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeImmutable;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachingFrequency;

class CoachingScheduleService
{
    public function isDue(LearningGoalEntity $goal, DateTimeImmutable $now): bool
    {
        if ($goal->getFrequency() === CoachingFrequency::MANUAL) {
            return false;
        }

        $scheduledAt = $this->parseScheduleTime($goal->getScheduleTime());
        if ($scheduledAt && $now->format('H:i') < $scheduledAt->format('H:i')) {
            return false;
        }

        if ($goal->getFrequency() === CoachingFrequency::DAILY) {
            return true;
        }

        return $this->matchesScheduledDay($goal->getScheduleDays(), $now);
    }

    public function generatedWindowStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTime(0, 0);
    }

    public function sourcePeriodStart(LearningGoalEntity $goal, DateTimeImmutable $now): DateTimeImmutable
    {
        return match ($goal->getFrequency()) {
            CoachingFrequency::WEEKLY => $now->modify('-7 days'),
            default => $now->modify('-1 day'),
        };
    }

    private function parseScheduleTime(?string $scheduleTime): ?DateTimeImmutable
    {
        if (!$scheduleTime) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!H:i', substr(trim($scheduleTime), 0, 5));

        return $parsed ?: null;
    }

    private function matchesScheduledDay(array $scheduleDays, DateTimeImmutable $now): bool
    {
        if ($scheduleDays === []) {
            return false;
        }

        $dayNumber = $now->format('N');
        $dayName = strtolower($now->format('l'));
        $shortDayName = strtolower($now->format('D'));

        foreach ($scheduleDays as $day) {
            $day = strtolower((string) $day);

            if ($day === $dayNumber || $day === $dayName || $day === $shortDayName) {
                return true;
            }
        }

        return false;
    }
}
