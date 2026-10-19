<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Easy\Container\Attributes\Inject;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * Opens sessions with MCP servers.
 *
 * The single way into the protocol client. It is given decrypted
 * credentials and the remembered protocol state, and hands state back; it
 * never reads or writes the database, so it can be used from a request, a
 * cron job, or a script alike.
 */
final class McpClient
{
    public function __construct(
        private readonly GuardedClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        #[Inject('version')]
        private readonly string $version = 'dev',
    ) {
    }

    public function session(
        Endpoint $endpoint,
        ProtocolState $state = new ProtocolState(),
    ): McpSession {
        return new McpSession(
            new Exchange($this->http, $this->requests, $this->streams),
            $endpoint,
            $state,
            ['name' => 'avatawork', 'version' => $this->version]
        );
    }
}
