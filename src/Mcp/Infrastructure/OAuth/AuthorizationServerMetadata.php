<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Domain\ValueObjects\Issuer;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;

/**
 * An authorization server's metadata (RFC 8414, or OpenID Connect
 * Discovery), checked for everything signing in relies on.
 */
final class AuthorizationServerMetadata
{
    /**
     * @param list<string> $scopesSupported
     * @param list<string> $authMethodsSupported
     */
    private function __construct(
        public readonly Issuer $issuer,
        public readonly string $authorizationEndpoint,
        public readonly string $tokenEndpoint,
        public readonly ?string $registrationEndpoint,
        public readonly array $scopesSupported,
        public readonly array $authMethodsSupported,
        public readonly bool $issParameterSupported,
        public readonly bool $metadataDocumentSupported,
    ) {
    }

    /**
     * @param array<string,mixed> $document
     * @param string $issuer The issuer the document was looked up for. The
     *  document must name exactly this one, or a server could publish
     *  metadata claiming to be another (RFC 8414 section 3.3).
     * @throws OAuthException
     */
    public static function fromDocument(array $document, string $issuer): self
    {
        $named = $document['issuer'] ?? null;

        if (!is_string($named) || self::bare($named) !== self::bare($issuer)) {
            throw new OAuthException(
                'The sign-in server published metadata for a different issuer.'
            );
        }

        $authorization = self::httpsUrl($document['authorization_endpoint'] ?? null);
        $token = self::httpsUrl($document['token_endpoint'] ?? null);

        if ($authorization === null || $token === null) {
            throw new OAuthException(
                'The sign-in server does not publish secure authorization and token endpoints.'
            );
        }

        $responseTypes = self::strings($document['response_types_supported'] ?? null);

        if ($responseTypes !== [] && !in_array('code', $responseTypes, true)) {
            throw new OAuthException(
                'The sign-in server does not support the authorization code flow.'
            );
        }

        // PKCE is required, and the only way to know a server supports it
        // is that it says so. A server that does not must be refused --
        // except Microsoft Entra, which takes S256 without saying so (Avatawork, k11).
        if (
            !in_array('S256', self::strings($document['code_challenge_methods_supported'] ?? null), true)
            && !ResourceIndicator::isEntra($authorization)
        ) {
            throw new OAuthException(
                'The sign-in server does not support PKCE, which is required to sign in securely.'
            );
        }

        // The document's own spelling: it is what the server puts in the
        // "iss" of its responses, which the callback checks.
        return new self(
            new Issuer($named),
            $authorization,
            $token,
            self::httpsUrl($document['registration_endpoint'] ?? null),
            self::strings($document['scopes_supported'] ?? null),
            self::strings($document['token_endpoint_auth_methods_supported'] ?? null),
            ($document['authorization_response_iss_parameter_supported'] ?? false) === true,
            ($document['client_id_metadata_document_supported'] ?? false) === true,
        );
    }

    /**
     * An issuer with a bare "/" path is the same URL without it -- Google's
     * protected-resource metadata names "https://accounts.google.com/",
     * while its own metadata says "https://accounts.google.com". Nothing
     * else is loosened.
     */
    private static function bare(string $issuer): string
    {
        return parse_url($issuer, PHP_URL_PATH) === '/' && parse_url($issuer, PHP_URL_QUERY) === null
            ? substr($issuer, 0, -1)
            : $issuer;
    }

    /**
     * The addresses an issuer's metadata may be published at, in the order
     * the MCP specification says to try them.
     *
     * @return list<string>
     */
    public static function locations(string $issuer): array
    {
        $parts = parse_url($issuer);
        $origin = sprintf(
            '%s://%s%s',
            $parts['scheme'] ?? 'https',
            $parts['host'] ?? '',
            isset($parts['port']) ? ':' . $parts['port'] : ''
        );
        $path = rtrim($parts['path'] ?? '', '/');

        if ($path === '') {
            return [
                $origin . '/.well-known/oauth-authorization-server',
                $origin . '/.well-known/openid-configuration',
            ];
        }

        return [
            $origin . '/.well-known/oauth-authorization-server' . $path,
            $origin . '/.well-known/openid-configuration' . $path,
            $origin . $path . '/.well-known/openid-configuration',
        ];
    }

    private static function httpsUrl(mixed $value): ?string
    {
        if (
            !is_string($value)
            || strlen($value) > 2048
            || strtolower((string) parse_url($value, PHP_URL_SCHEME)) !== 'https'
            || parse_url($value, PHP_URL_HOST) === null
        ) {
            return null;
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, 'is_string'))
            : [];
    }
}
