<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client\Exceptions;

/**
 * The server wants credentials it was not given, or refused the ones it
 * was: HTTP 401 or 403.
 *
 * Carries the WWW-Authenticate header, which is where an MCP server points
 * to its authorization metadata -- the starting point for signing in.
 */
class McpUnauthorizedException extends McpException
{
    public function __construct(
        public readonly int $status,
        public readonly string $wwwAuthenticate,
    ) {
        parent::__construct(
            $status === 403
                ? 'The server refused access with the credentials provided.'
                : 'The server requires signing in.'
        );
    }
}
