<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

use InvalidArgumentException;

final readonly class WatchDiscoveryRequest
{
    public const MAX_RESULTS = 100;

    public function __construct(
        public string $tenantKey,
        public string $query,
        public int $maxResults = 10,
        public string $language = 'fr',
        public string $country = 'fr',
    ) {
        if (
            trim($tenantKey) === ''
            || trim($query) === ''
            || $maxResults < 1
            || $maxResults > self::MAX_RESULTS
        ) {
            throw new InvalidArgumentException('Invalid watch discovery request.');
        }
    }
}
