<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Companion\Infrastructure\Chat\CompanionToolProvider;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

/**
 * Portia on the person's computer: the Chat's tool, and the way a linked computer listens on the event server. The
 * settings page is in the navigation Helper.
 */
final class CompanionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private ServiceCollectionInterface $services)
    {
    }

    public function bootstrap(): void
    {
        $this->services->add('companion', CompanionToolProvider::class, DynamicToolProviderInterface::class);
        // The key is the kind of subscriber: the event server knows the computer as « device:<its id> ».
        $this->services->add('device', DeviceAuthenticator::class, ConnectionAuthenticatorInterface::class);
    }
}
