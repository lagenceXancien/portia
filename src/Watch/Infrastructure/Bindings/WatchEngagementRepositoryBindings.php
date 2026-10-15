<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchFeedbackRepositoryInterface;
use Watch\Domain\Repositories\WatchReadStateRepositoryInterface;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchAlertRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchDigestRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchFeedbackRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchReadStateRepository;

final class WatchEngagementRepositoryBindings implements
    WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(
                WatchAlertRepositoryInterface::class,
                WatchAlertRepository::class,
            )
            ->set(
                WatchDigestRepositoryInterface::class,
                WatchDigestRepository::class,
            )
            ->set(
                WatchFeedbackRepositoryInterface::class,
                WatchFeedbackRepository::class,
            )
            ->set(
                WatchReadStateRepositoryInterface::class,
                WatchReadStateRepository::class,
            );
    }
}
