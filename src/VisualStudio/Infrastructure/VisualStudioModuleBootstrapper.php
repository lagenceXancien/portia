<?php

declare(strict_types=1);

namespace VisualStudio\Infrastructure;

use Application;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use VisualStudio\Infrastructure\Repositories\DoctrineOrm\VisualStudioProjectRepository;

class VisualStudioModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            VisualStudioProjectRepositoryInterface::class,
            VisualStudioProjectRepository::class
        );
    }
}
