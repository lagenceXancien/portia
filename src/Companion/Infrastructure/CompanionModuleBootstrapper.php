<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Companion\Infrastructure\Chat\CompanionToolProvider;
use Companion\Infrastructure\Listeners\ExpireComputerActions;
use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

/**
 * Portia on the person's computer: the Chat's tools, the way a linked computer listens on the event server, and the
 * cron run that gives up the actions nobody finished. The settings page is in the navigation Helper.
 */
final class CompanionModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private ServiceCollectionInterface $services, private ArrayMapper $events)
    {
    }

    public function bootstrap(): void
    {
        $this->services->add('companion', CompanionToolProvider::class, DynamicToolProviderInterface::class);
        // The key is the kind of subscriber: the event server knows the computer as « device:<its id> ».
        $this->services->add('device', DeviceAuthenticator::class, ConnectionAuthenticatorInterface::class);
        $this->events->addEventListener(CronEvent::class, ExpireComputerActions::class);
    }
}
