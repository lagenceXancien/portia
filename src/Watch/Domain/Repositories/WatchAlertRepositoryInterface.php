<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;

interface WatchAlertRepositoryInterface extends RepositoryInterface
{
    public function add(WatchAlertEntity $alert): static;
    public function find(Id $identifier): ?WatchAlertEntity;
    public function findBySignal(WatchSignalEntity $signal): ?WatchAlertEntity;
    public function findActiveSemantic(
        WatchEntity $watch,
        string $semanticKey,
        DateTimeInterface $referenceTime,
    ): ?WatchAlertEntity;
    public function filterByWatch(WatchEntity $watch): static;
    public function filterByRun(WatchRunEntity $run): static;
    /** @return Iterator<WatchAlertEntity> */
    public function pendingDelivery(int $limit = 100): Iterator;
}
