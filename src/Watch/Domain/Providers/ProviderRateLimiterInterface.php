<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

interface ProviderRateLimiterInterface
{
    public function consume(string $provider, string $tenantKey, int $limit, int $windowSeconds): void;
}
