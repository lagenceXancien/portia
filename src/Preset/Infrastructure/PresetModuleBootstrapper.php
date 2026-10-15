<?php

declare(strict_types=1);

namespace Preset\Infrastructure;

use Application;
use Override;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Infrastructure\DoctrineOrm\PresetOutputTemplateRepository;
use Preset\Infrastructure\DoctrineOrm\PresetRepository;
use Preset\Infrastructure\Services\SeedSourceRegistry;
use Shared\Infrastructure\BootstrapperInterface;

class PresetModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private Application $app)
    {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            PresetRepositoryInterface::class,
            PresetRepository::class
        );

        $this->app->set(
            PresetOutputTemplateRepositoryInterface::class,
            PresetOutputTemplateRepository::class
        );
        // One instance: plugins add their sets to it in boot(), and the
        // Starter content pages read it back.
        $this->app->set(SeedSourceRegistry::class, new SeedSourceRegistry());
    }
}
