<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Domain\ValueObjects\ServerUrl;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;

/**
 * Finds out how to sign in to an MCP server.
 *
 * The server's protected resource metadata (RFC 9728) names its
 * authorization servers; each one's own metadata (RFC 8414 or OpenID
 * Connect Discovery) gives the endpoints. Both documents are looked up
 * where the MCP specification says, in its order.
 *
 * A server that publishes no resource metadata is treated the way the
 * 2025-03-26 revision of the specification described: its own origin is
 * its authorization server. Servers built to that revision are still
 * common.
 */
final class MetadataDiscovery
{
    public function __construct(
        private readonly OAuthHttp $http,
    ) {
    }

    /**
     * @param Challenge|null $challenge The server's challenge from a refused
     *  request, if there was one. Its metadata address is preferred, and
     *  its scopes are what the refused request needed.
     * @throws OAuthException
     */
    public function discover(ServerUrl $server, ?Challenge $challenge = null): ServerAuthorization
    {
        $resource = $this->resourceMetadata($server, $challenge);

        if ($resource === null) {
            $issuers = [self::origin($server->value)];
            $identifier = self::canonical($server->value);
            $scopes = [];
        } else {
            $identifier = $resource['resource'];
            $issuers = $resource['authorization_servers'];
            $scopes = $resource['scopes_supported'];
        }

        $metadata = null;
        $failure = null;

        foreach ($issuers as $issuer) {
            try {
                $metadata = $this->serverMetadata($issuer);
                break;
            } catch (OAuthException $e) {
                $failure = $e;
            }
        }

        if ($metadata === null) {
            throw $failure ?? new OAuthException(
                'The server does not say how to sign in to it.'
            );
        }

        // The scopes a refused request asked for are what it needs; failing
        // that, the ones the server says basic use requires.
        $scope = $challenge?->scope ?? ($scopes === [] ? null : implode(' ', $scopes));

        return new ServerAuthorization($metadata, $identifier, $scope);
    }

    /**
     * Whether the server publishes protected-resource metadata, and so
     * signs its users in -- even when it answers unauthenticated requests,
     * as servers that list their tools openly but guard every call do.
     *
     * Only an explicit metadata document counts: the older convention that
     * a server's own origin is its authorization server would mistake any
     * site with a sign-in of its own for one.
     */
    public function publishesMetadata(ServerUrl $server): bool
    {
        try {
            return $this->resourceMetadata($server, null) !== null;
        } catch (OAuthException) {
            return false;
        }
    }

    /**
     * @return array{resource:string,authorization_servers:list<string>,scopes_supported:list<string>}|null
     * @throws OAuthException
     */
    private function resourceMetadata(ServerUrl $server, ?Challenge $challenge): ?array
    {
        $origin = self::origin($server->value);
        $path = rtrim((string) parse_url($server->value, PHP_URL_PATH), '/');

        $locations = array_values(array_unique(array_filter([
            $challenge?->resourceMetadata,
            $path === '' ? null : $origin . '/.well-known/oauth-protected-resource' . $path,
            $origin . '/.well-known/oauth-protected-resource',
        ])));

        foreach ($locations as $location) {
            $document = $this->http->getJson($location);

            if ($document === null) {
                continue;
            }

            $resource = $document['resource'] ?? null;

            if (!is_string($resource) || !self::covers($resource, $server->value)) {
                // Metadata for some other resource: a token issued for it
                // would be sent to a server it was not meant for.
                throw new OAuthException(
                    'The server\'s sign-in metadata describes a different address.'
                );
            }

            $issuers = array_values(array_filter(
                is_array($document['authorization_servers'] ?? null) ? $document['authorization_servers'] : [],
                static fn (mixed $issuer): bool => is_string($issuer)
                    && strtolower((string) parse_url($issuer, PHP_URL_SCHEME)) === 'https'
                    && parse_url($issuer, PHP_URL_HOST) !== null
            ));

            if ($issuers === []) {
                throw new OAuthException(
                    'The server\'s sign-in metadata names no secure authorization server.'
                );
            }

            $scopes = is_array($document['scopes_supported'] ?? null)
                ? array_values(array_filter(
                    $document['scopes_supported'],
                    // RFC 6749 section 3.3: printable ASCII, no space, quote
                    // or backslash.
                    static fn (mixed $scope): bool => is_string($scope)
                        && preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/', $scope) === 1
                ))
                : [];

            return [
                'resource' => $resource,
                'authorization_servers' => $issuers,
                'scopes_supported' => $scopes,
            ];
        }

        return null;
    }

    /**
     * @throws OAuthException
     */
    private function serverMetadata(string $issuer): AuthorizationServerMetadata
    {
        foreach (AuthorizationServerMetadata::locations($issuer) as $location) {
            $document = $this->http->getJson($location);

            if ($document !== null) {
                return AuthorizationServerMetadata::fromDocument($document, $issuer);
            }
        }

        throw new OAuthException(
            'The sign-in server does not publish its metadata.'
        );
    }

    /**
     * Whether a resource identifier covers the server URL: same origin, and
     * a path that is the server's path or a parent of it. Servers commonly
     * name their origin, or their endpoint, and both are the same resource.
     */
    private static function covers(string $resource, string $server): bool
    {
        if (strtolower(self::origin($resource)) !== strtolower(self::origin($server))) {
            return false;
        }

        $resourcePath = rtrim((string) parse_url($resource, PHP_URL_PATH), '/');
        $serverPath = rtrim((string) parse_url($server, PHP_URL_PATH), '/');

        return $resourcePath === ''
            || $resourcePath === $serverPath
            || str_starts_with($serverPath, $resourcePath . '/');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        return sprintf(
            '%s://%s%s',
            strtolower($parts['scheme'] ?? 'https'),
            strtolower($parts['host'] ?? ''),
            isset($parts['port']) ? ':' . $parts['port'] : ''
        );
    }

    /**
     * The canonical form of a server URL as a resource identifier (RFC 8707):
     * lower-case scheme and host, no trailing slash, no fragment.
     */
    private static function canonical(string $url): string
    {
        $parts = parse_url($url);
        $path = rtrim($parts['path'] ?? '', '/');

        return self::origin($url)
            . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
