<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Application;
use Easy\Container\Attributes\Inject;
use Override;
use Realtime\Application\PresenceInterface;
use Realtime\Application\SignalInterface;
use Shared\Infrastructure\BootstrapperInterface;

final class RealtimeModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        #[Inject('config.realtime.enabled')]
        private bool $enabled,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Off by default: the application then runs exactly as it does without an event server.
        $this->app->set(
            SignalInterface::class,
            $this->enabled ? CentrifugoSignal::class : NullSignal::class,
        );
        $this->app->set(
            PresenceInterface::class,
            $this->enabled ? CentrifugoPresence::class : NullPresence::class,
        );
    }
}
