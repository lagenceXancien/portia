<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Watch\Domain\Entities\WatchWorkerHeartbeatEntity;
use Watch\Domain\Repositories\WatchWorkerHeartbeatRepositoryInterface;

final readonly class WatchWorkerHeartbeatService
{
    public function __construct(private WatchWorkerHeartbeatRepositoryInterface $heartbeats)
    {
    }

    /** @param array<string,string|int|float|bool|null> $metadata */
    public function beat(string $workerName, string $taskQueue, string $status = 'healthy', array $metadata = []): void
    {
        $heartbeat = $this->heartbeats->findByName($workerName)
            ?? new WatchWorkerHeartbeatEntity($workerName, $taskQueue, $status, $metadata);
        $heartbeat->beat($taskQueue, $status, $metadata);
        $this->heartbeats->add($heartbeat)->flush();
    }
}
