<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;

interface WatchDigestRepositoryInterface extends RepositoryInterface
{
    public function add(WatchDigestEntity $digest): static;
    public function find(Id $identifier): ?WatchDigestEntity;
    public function findWindow(
        WatchEntity $watch,
        DateTimeInterface $start,
        DateTimeInterface $end,
    ): ?WatchDigestEntity;
    public function filterByWatch(WatchEntity $watch): static;
    /** @return Iterator<WatchDigestEntity> */
    public function pendingDelivery(int $limit = 100): Iterator;
}
