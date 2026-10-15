<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Application\Services\WatchQuotaTransactionInterface;
use Watch\Application\Services\WatchRunAdmissionService;
use Watch\Application\Services\WatchRunAdmissionServiceInterface;
use Watch\Application\Services\WatchRunCreditEstimator;
use Watch\Application\Services\WatchRunCreditEstimatorInterface;
use Watch\Application\Services\WatchRunDispatcher;
use Watch\Application\Services\WatchRunDispatcherInterface;
use Watch\Application\Services\WatchRunQuotaStoreInterface;
use Watch\Infrastructure\Repositories\DoctrineOrm\DoctrineWatchQuotaTransaction;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchRunQuotaStore;

final class WatchAdmissionBindings implements WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(
                WatchRunCreditEstimatorInterface::class,
                WatchRunCreditEstimator::class,
            )
            ->set(
                WatchQuotaTransactionInterface::class,
                DoctrineWatchQuotaTransaction::class,
            )
            ->set(
                WatchRunAdmissionServiceInterface::class,
                WatchRunAdmissionService::class,
            )
            ->set(
                WatchRunDispatcherInterface::class,
                WatchRunDispatcher::class,
            )
            ->set(
                WatchRunQuotaStoreInterface::class,
                WatchRunQuotaStore::class,
            );
    }
}
