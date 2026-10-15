<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Iterator;
use Watch\Domain\Entities\WatchRunEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WatchRunQuotaStoreInterface
{
    /** @return array{reserved:float,committed:float} */
    public function usageForPeriod(
        DateTimeImmutable $periodStart,
        WorkspaceEntity $workspace,
    ): array;

    /** @return Iterator<WatchRunEntity> */
    public function expiredReservations(DateTimeImmutable $now, int $limit = 100): Iterator;
}
