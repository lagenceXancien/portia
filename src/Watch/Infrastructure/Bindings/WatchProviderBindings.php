<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Domain\Providers\ProviderRateLimiterInterface;
use Watch\Domain\Providers\WatchProviderRegistryInterface;
use Watch\Infrastructure\Notifications\DefaultWatchNotificationGateway;
use Watch\Infrastructure\Observability\OtlpHttpWatchTelemetry;
use Watch\Infrastructure\Providers\PersistentProviderRateLimiter;
use Watch\Infrastructure\Providers\WatchProviderRegistry;

final class WatchProviderBindings implements WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(
                WatchProviderRegistryInterface::class,
                WatchProviderRegistry::class,
            )
            ->set(
                ProviderRateLimiterInterface::class,
                PersistentProviderRateLimiter::class,
            )
            ->set(
                WatchNotificationGatewayInterface::class,
                DefaultWatchNotificationGateway::class,
            )
            ->set(
                WatchTelemetryInterface::class,
                OtlpHttpWatchTelemetry::class,
            );
    }
}
