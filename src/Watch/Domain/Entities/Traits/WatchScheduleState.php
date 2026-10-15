<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Watch\Domain\ValueObjects\WatchStatus;

trait WatchScheduleState
{
    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchStatus::class)]
    private WatchStatus $status = WatchStatus::ACTIVE;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'next_run_at', nullable: true)]
    private ?DateTimeInterface $nextRunAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'next_digest_at', nullable: true)]
    private ?DateTimeInterface $nextDigestAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'archived_at', nullable: true)]
    private ?DateTimeInterface $archivedAt = null;

    protected function initializeSchedule(DateTimeImmutable $timestamp): void
    {
        $this->nextRunAt = $timestamp;
        $this->nextDigestAt = $this->calculateNextDigestAt($timestamp);
    }

    public function getStatus(): WatchStatus
    {
        return $this->status;
    }

    public function getNextRunAt(): ?DateTimeInterface
    {
        return $this->nextRunAt;
    }

    public function getNextDigestAt(): ?DateTimeInterface
    {
        return $this->nextDigestAt;
    }

    public function getArchivedAt(): ?DateTimeInterface
    {
        return $this->archivedAt;
    }

    public function activate(): self
    {
        $timestamp = new DateTimeImmutable();
        $this->status = WatchStatus::ACTIVE;
        $this->archivedAt = null;
        $this->nextRunAt ??= $timestamp;
        $this->nextDigestAt = $this->digestEnabled ? $this->calculateNextDigestAt($timestamp) : null;
        $this->touch();
        return $this;
    }

    public function pause(): self
    {
        $this->status = WatchStatus::PAUSED;
        $this->nextRunAt = null;
        $this->nextDigestAt = null;
        $this->touch();
        return $this;
    }

    public function archive(): self
    {
        $timestamp = new DateTimeImmutable();
        $this->status = WatchStatus::ARCHIVED;
        $this->archivedAt = $timestamp;
        $this->nextRunAt = null;
        $this->nextDigestAt = null;
        $this->updatedAt = $timestamp;
        return $this;
    }

    public function reschedule(DateTimeImmutable $nextRunAt): self
    {
        $this->nextRunAt = $this->status === WatchStatus::ACTIVE ? $nextRunAt : null;
        $this->touch();
        return $this;
    }

    public function scheduleNextDigest(DateTimeImmutable $after): self
    {
        $this->nextDigestAt = $this->digestEnabled && $this->status === WatchStatus::ACTIVE
            ? $this->calculateNextDigestAt($after)
            : null;
        $this->touch();
        return $this;
    }

    protected function refreshDigestSchedule(DateTimeImmutable $after): void
    {
        $this->nextDigestAt = $this->digestEnabled && $this->status === WatchStatus::ACTIVE
            ? $this->calculateNextDigestAt($after)
            : null;
    }

    private function calculateNextDigestAt(DateTimeImmutable $after): DateTimeImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->digestTime));
        $localTime = $after->setTimezone(new DateTimeZone($this->timezone));
        $candidate = $localTime->setTime($hour, $minute, 0);
        if ($candidate <= $localTime) {
            $candidate = $candidate->modify('+1 day');
        }
        return $candidate->setTimezone(new DateTimeZone('UTC'));
    }
}
