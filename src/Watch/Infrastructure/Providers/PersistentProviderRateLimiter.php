<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Shared\Infrastructure\Security\PersistentRateLimiter;
use Watch\Domain\Providers\ProviderRateLimiterInterface;

final class PersistentProviderRateLimiter implements ProviderRateLimiterInterface
{
    public function __construct(private PersistentRateLimiter $limiter)
    {
    }

    public function consume(string $provider, string $tenantKey, int $limit, int $windowSeconds): void
    {
        $decision = $this->limiter->consume(
            'watch-provider-' . strtolower($provider),
            $tenantKey,
            $limit,
            $windowSeconds,
        );
        if (!$decision->allowed) {
            throw new ProviderRateLimitException($decision->retryAfter);
        }
    }
}
