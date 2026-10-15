<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

/**
 * How to sign in to one MCP server: which authorization server to use, the
 * resource identifier to ask a token for, and the scopes to ask for.
 */
final class ServerAuthorization
{
    public function __construct(
        public readonly AuthorizationServerMetadata $server,
        public readonly string $resource,
        public readonly ?string $scope,
    ) {
    }
}
