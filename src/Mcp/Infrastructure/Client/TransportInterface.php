<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Infrastructure\Client\Exceptions\McpProtocolException;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;

/**
 * One generation of the protocol over Streamable HTTP.
 */
interface TransportInterface
{
    /**
     * Send a request and return its result.
     *
     * Retries only where the server provably refused the request before
     * acting on it. A request that fails in flight is never repeated: for a
     * tool call it may already have run, and running it twice could mean a
     * second payment, a second message, a second anything.
     *
     * @param array<string,mixed> $params
     * @param array<string,string> $headers Extra headers, such as Mcp-Param-*.
     * @return array<string,mixed>
     * @throws McpProtocolException
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function request(string $method, array $params, Limits $limits, array $headers = []): array;

    /** What to remember about the server once the session is over. */
    public function state(): ProtocolState;
}
