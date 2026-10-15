<?php

declare(strict_types=1);

namespace Option\Infrastructure;

use Application;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Easy\Container\Container;
use Easy\Container\Attributes\Inject;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

class OptionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private Container $container,
        private OptionResolver $resolver,
        #[Inject('config.environment')]
        private string $environment = 'install',
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Register repository implementations
        $this->app->set(
            OptionRepositoryInterface::class,
            OptionRepository::class
        );

        // Register resolver after its repository binding exists.
        $this->container->pushResolver($this->resolver);

        if (strtolower($this->environment) === 'prod') {
            // Force a complete authenticated decode during production boot.
            // Tampered envelopes and forbidden legacy plaintext then fail
            // before a request can consume integration credentials.
            try {
                $this->resolver->verifyStorage();
            } catch (TableNotFoundException) {
                // Fresh database: the option storage does not exist yet, so
                // there is nothing to verify. The migrations run by this very
                // boot (bin/console migrations:migrate) create it.
            }
        }
    }
}
