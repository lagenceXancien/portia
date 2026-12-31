<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Easy\Http\ResponseEmitter\EmitterInterface;
use Easy\Http\Server\DispatcherInterface;
use Easy\Router\Dispatcher;
use Shared\Infrastructure\Http\ChunkedSapiEmitter;
use Shared\Infrastructure\ServiceProviderInterface;

class HttpServiceProvider implements ServiceProviderInterface
{
    /** @inheritDoc */
    public function register(Application $app): void
    {
        $app
            ->set(EmitterInterface::class, ChunkedSapiEmitter::class)
            ->set(DispatcherInterface::class, Dispatcher::class);
    }
}
