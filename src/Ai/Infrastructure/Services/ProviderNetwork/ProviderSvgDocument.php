<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

final class ProviderSvgDocument
{
    public function __construct(
        public readonly string $contents,
        public readonly int $width,
        public readonly int $height,
    ) {
    }
}
