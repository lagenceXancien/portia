<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure;

use Application;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderContextBlockRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderWorkRepositoryInterface;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderContactRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderContextBlockRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderItemRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderLinkRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderTaskRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderWorkRepository;

class WorkFolderModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            WorkFolderRepositoryInterface::class,
            WorkFolderRepository::class
        );

        $this->app->set(
            WorkFolderContactRepositoryInterface::class,
            WorkFolderContactRepository::class
        );

        $this->app->set(
            WorkFolderContextBlockRepositoryInterface::class,
            WorkFolderContextBlockRepository::class
        );

        $this->app->set(
            WorkFolderItemRepositoryInterface::class,
            WorkFolderItemRepository::class
        );

        $this->app->set(
            WorkFolderLinkRepositoryInterface::class,
            WorkFolderLinkRepository::class
        );

        $this->app->set(
            WorkFolderTaskRepositoryInterface::class,
            WorkFolderTaskRepository::class
        );

        $this->app->set(
            WorkFolderWorkRepositoryInterface::class,
            WorkFolderWorkRepository::class
        );
    }
}
