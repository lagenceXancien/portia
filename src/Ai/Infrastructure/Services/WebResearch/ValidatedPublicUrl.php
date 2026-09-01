<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

final readonly class ValidatedPublicUrl
{
    /** @param non-empty-list<string> $ips */
    public function __construct(
        public string $url,
        public string $host,
        public array $ips,
    ) {
    }
}
