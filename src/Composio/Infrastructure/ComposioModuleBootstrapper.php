<?php

declare(strict_types=1);

namespace Composio\Infrastructure;

use Application;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use Composio\Infrastructure\Repositories\DoctrineOrm\ComposioExecutionRepository;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Composio\Infrastructure\Privacy\ComposioPrivacyErasureAdapter;
use Composio\Infrastructure\Tools\ComposioToolProvider;
use Composio\Infrastructure\Repositories\DoctrineOrm\ComposioConnectionRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;

/**
 * Composio hands the assistant the external tools a person has connected
 * (Gmail, GitHub, Slack…). Connections belong to a person, scoped by the
 * workspace they were made in, exactly as Microsoft delegated credentials do.
 *
 * Registered before the AI module: the tool collection is built while that
 * one boots, so anything Composio contributes has to exist by then.
 */
class ComposioModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ServiceCollectionInterface $serviceCollection,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            ComposioConnectionRepositoryInterface::class,
            ComposioConnectionRepository::class
        );

        $this->app->set(
            ComposioExecutionRepositoryInterface::class,
            ComposioExecutionRepository::class
        );

        // Account erasure asks every registered subprocessor to erase the
        // subject. Composio is the first one Avatawork has.
        $this->serviceCollection->add(
            'composio',
            ComposioPrivacyErasureAdapter::class,
            ExternalPrivacyErasureAdapterInterface::class
        );

        // The tool collection reads its providers from here when it is built,
        // which happens after this module boots.
        $this->serviceCollection->add(
            'composio',
            ComposioToolProvider::class,
            DynamicToolProviderInterface::class
        );
    }
}
