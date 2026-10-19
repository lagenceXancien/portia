<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

final class ProviderRateLimitException extends WatchProviderException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Watch provider rate limit reached.');
    }
}
