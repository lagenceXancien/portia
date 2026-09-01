<?php

namespace Dataset\Infrastructure;

use Application;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Infrastructure\Repositories\DoctrineOrm\DataUnitRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

class DatasetModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app
    ) {}

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            DataUnitRepositoryInterface::class,
            DataUnitRepository::class
        );
    }
}
