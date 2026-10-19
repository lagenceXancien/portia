<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;

interface WatchRunAdmissionServiceInterface
{
    public function admit(
        WatchEntity $watch,
        string $idempotencyKey,
        string $trigger,
        string $workflowId,
        ?DateTimeImmutable $now = null,
    ): WatchRunAdmissionResult;

    /** @return list<WatchRunEntity> */
    public function recoverExpiredReservations(
        ?DateTimeImmutable $now = null,
        int $limit = 100,
    ): array;
}
