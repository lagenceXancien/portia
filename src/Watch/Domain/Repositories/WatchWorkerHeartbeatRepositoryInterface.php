<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Watch\Domain\Entities\WatchWorkerHeartbeatEntity;

interface WatchWorkerHeartbeatRepositoryInterface extends RepositoryInterface
{
    public function add(WatchWorkerHeartbeatEntity $heartbeat): static;
    public function findByName(string $workerName): ?WatchWorkerHeartbeatEntity;
}
