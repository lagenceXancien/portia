<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Companion\Infrastructure\Chat\CompanionToolProvider;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

/** Portia on the person's computer: the Chat's tool. The settings page is in the navigation Helper. */
final class CompanionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private ServiceCollectionInterface $services)
    {
    }

    public function bootstrap(): void
    {
        $this->services->add('companion', CompanionToolProvider::class, DynamicToolProviderInterface::class);
    }
}
