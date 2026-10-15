<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

final readonly class GraphTransportResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }
}
