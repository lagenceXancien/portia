<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

use InvalidArgumentException;

final readonly class WatchCollectionRequest
{
    public function __construct(
        public string $tenantKey,
        public string $url,
    ) {
        if (trim($tenantKey) === '' || trim($url) === '') {
            throw new InvalidArgumentException('Invalid watch collection request.');
        }
    }
}
