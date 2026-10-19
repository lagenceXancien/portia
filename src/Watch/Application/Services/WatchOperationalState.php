<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;

final readonly class WatchOperationalState
{
    public const ARCHIVED = 'archived';
    public const PAUSED = 'paused';
    public const ERROR = 'error';
    public const DEGRADED = 'degraded';
    public const OVERDUE = 'overdue';
    public const HEALTHY = 'healthy';

    /** An active watch is late once its due date is more than this old. */
    public const OVERDUE_GRACE_MINUTES = 5;

    public function __construct(
        public string $status,
        public bool $overdue,
    ) {
    }

    public static function for(WatchEntity $watch, ?DateTimeImmutable $now = null): self
    {
        $now ??= new DateTimeImmutable();
        $overdue = self::isOverdue($watch, $now);

        $status = match (true) {
            $watch->getStatus() === WatchStatus::ARCHIVED => self::ARCHIVED,
            $watch->getStatus() === WatchStatus::PAUSED => self::PAUSED,
            $watch->getHealth() === WatchHealth::ERROR => self::ERROR,
            $watch->getHealth() === WatchHealth::DEGRADED => self::DEGRADED,
            $overdue => self::OVERDUE,
            default => self::HEALTHY,
        };

        return new self($status, $overdue);
    }

    private static function isOverdue(WatchEntity $watch, DateTimeImmutable $now): bool
    {
        if ($watch->getStatus() !== WatchStatus::ACTIVE) {
            return false;
        }

        $nextRunAt = $watch->getNextRunAt();
        if (!$nextRunAt instanceof DateTimeInterface) {
            return true;
        }

        $deadline = $now->modify('-' . self::OVERDUE_GRACE_MINUTES . ' minutes');

        return $nextRunAt < $deadline;
    }
}
