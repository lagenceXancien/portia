<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

final readonly class ProviderMediaType
{
    public function __construct(
        public string $contentType,
        public string $extension,
    ) {
    }
}
