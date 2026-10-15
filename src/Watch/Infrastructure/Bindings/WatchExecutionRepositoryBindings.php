<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;
use Watch\Domain\Repositories\WatchWorkerHeartbeatRepositoryInterface;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchRunRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchWorkerHeartbeatRepository;

final class WatchExecutionRepositoryBindings implements
    WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(WatchRepositoryInterface::class, WatchRepository::class)
            ->set(WatchRunRepositoryInterface::class, WatchRunRepository::class)
            ->set(
                WatchWorkerHeartbeatRepositoryInterface::class,
                WatchWorkerHeartbeatRepository::class,
            );
    }
}
