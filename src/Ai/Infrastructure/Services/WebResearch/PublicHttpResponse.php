<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

final readonly class PublicHttpResponse
{
    public function __construct(
        public string $body,
        public string $contentType,
        public string $url,
        public int $status,
    ) {
    }
}
