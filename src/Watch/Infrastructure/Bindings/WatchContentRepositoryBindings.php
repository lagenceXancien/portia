<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchDocumentRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchSignalRepository;
use Watch\Infrastructure\Repositories\DoctrineOrm\WatchSourceRepository;

final class WatchContentRepositoryBindings implements
    WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(
                WatchDocumentRepositoryInterface::class,
                WatchDocumentRepository::class,
            )
            ->set(
                WatchSignalRepositoryInterface::class,
                WatchSignalRepository::class,
            )
            ->set(
                WatchSourceRepositoryInterface::class,
                WatchSourceRepository::class,
            );
    }
}
