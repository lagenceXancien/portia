<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchRunEntity;

final readonly class WatchRunAdmissionResult
{
    public const CREATED = 'created';
    public const EXISTING = 'existing';
    public const QUOTA_BLOCKED = 'quota_blocked';
    public const LAUNCH = 'launch';
    public const SKIP = 'skip';

    public bool $shouldLaunch;

    public function __construct(
        public string $status,
        public ?WatchRunEntity $run,
        string $launchDirective = self::SKIP,
        public float $required = 0,
        public ?float $remaining = null,
        public ?DateTimeImmutable $resetsAt = null,
    ) {
        $this->shouldLaunch = $launchDirective === self::LAUNCH;
    }

    public function isQuotaBlocked(): bool
    {
        return $this->status === self::QUOTA_BLOCKED;
    }
}
