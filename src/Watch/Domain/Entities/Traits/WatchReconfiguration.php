<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateInterval;
use DateTimeImmutable;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchStatus;

trait WatchReconfiguration
{
    /** @param array<string,mixed>|null $config */
    public function reconfigure(
        ?string $name = null,
        ?WatchMode $mode = null,
        ?string $topic = null,
        ?int $frequencyMinutes = null,
        ?string $timezone = null,
        ?array $config = null,
        ?string $objective = null,
    ): self {
        $this->applyDefinition($name, $mode, $topic, $objective);
        $this->applyFrequencyChange($frequencyMinutes);
        $this->applyTimezoneChange($timezone);
        if ($config !== null) {
            $this->replaceProviderConfig($config);
        }
        $this->touch();
        return $this;
    }

    private function applyFrequencyChange(?int $frequencyMinutes): void
    {
        if ($frequencyMinutes === null) {
            return;
        }
        $this->replaceFrequency($frequencyMinutes);
        if ($this->status !== WatchStatus::ACTIVE || $this->nextRunAt === null) {
            return;
        }
        $lastRun = $this->lastRunAt === null
            ? new DateTimeImmutable()
            : new DateTimeImmutable($this->lastRunAt->format(DATE_ATOM));
        $latestRun = $lastRun->add(new DateInterval('PT' . $this->frequencyMinutes . 'M'));
        if ($latestRun < $this->nextRunAt) {
            $this->nextRunAt = $latestRun;
        }
    }

    private function applyTimezoneChange(?string $timezone): void
    {
        if ($timezone === null) {
            return;
        }
        $this->replaceTimezone($timezone);
        $this->refreshDigestSchedule(new DateTimeImmutable());
    }
}
