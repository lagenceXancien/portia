<?php

declare(strict_types=1);

namespace Import\Infrastructure;

use Application;
use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Import\Domain\Repositories\ImportJobRepositoryInterface;
use Import\Domain\Services\MigrationAdapterInterface;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptMigrationAdapter;
use Import\Infrastructure\Listeners\ProcessImportJobs;
use Import\Infrastructure\Repositories\DoctrineOrm\ImportJobRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

class ImportModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ArrayMapper $mapper,
        private ServiceCollectionInterface $serviceCollection,
    ) {}

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementation
        $this->app->set(
            ImportJobRepositoryInterface::class,
            ImportJobRepository::class
        );

        // Register event listeners
        $this->mapper->addEventListener(
            CronEvent::class,
            ProcessImportJobs::class
        );

        // Migration adapters, by the source name of the import job
        $this->serviceCollection->add(
            ChatGptMigrationAdapter::KEY,
            ChatGptMigrationAdapter::class,
            MigrationAdapterInterface::class
        );
    }
}
