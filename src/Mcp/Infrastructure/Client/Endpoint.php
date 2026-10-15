<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\ServerUrl;

/**
 * Where to reach a server and what to send with every request.
 *
 * The headers are the connection's credentials already decrypted -- an
 * Authorization bearer token, API-key headers. This client never touches
 * the encrypted store; whoever builds an Endpoint decides what it carries,
 * and it lives only as long as the request that built it.
 */
final class Endpoint
{
    /**
     * @param array<string,string> $headers
     */
    public function __construct(
        public readonly ServerUrl $url,
        public readonly array $headers = [],
    ) {
    }
}
