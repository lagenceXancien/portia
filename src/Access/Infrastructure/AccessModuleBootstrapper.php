<?php

declare(strict_types=1);

namespace Access\Infrastructure;

use Access\Application\Services\ResourcePublisherRegistry;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Infrastructure\Publishing\ClientPresentationPublisher;
use Access\Infrastructure\Publishing\VisualStudioProjectPublisher;
use Access\Infrastructure\Repositories\DoctrineOrm\ResourceAccessGrantRepository;
use Application;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

final class AccessModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private Application $app)
    {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            ResourceAccessGrantRepositoryInterface::class,
            ResourceAccessGrantRepository::class,
        );

        // The only place that knows which modules can publish a link. A type
        // absent from this list has no public sharing, and the interface says
        // so by leaving the section out entirely.
        $this->app->set(
            ResourcePublisherRegistry::class,
            new ResourcePublisherRegistry(
                new ClientPresentationPublisher(),
                new VisualStudioProjectPublisher(),
            ),
        );
    }
}
