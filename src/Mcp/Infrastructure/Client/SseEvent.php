<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * One dispatched server-sent event.
 */
final class SseEvent
{
    public function __construct(
        public readonly string $type,
        public readonly string $data,
        public readonly ?string $id,
    ) {
    }
}
