<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

/**
 * Avatawork (k06): whether a sign-in server takes the RFC 8707 `resource`
 * parameter. Microsoft Entra's v2 endpoint refuses it next to scopes, which
 * already name the API; every other server expects it. Carried over from our
 * MCP module, where L'Agence X signs in through Entra.
 */
final class ResourceIndicator
{
    public static function sendsTo(string $endpoint): bool
    {
        return !self::isEntra($endpoint);
    }

    /**
     * Whether an address belongs to Microsoft Entra. Entra also takes PKCE
     * (S256) without listing code_challenge_methods_supported in its
     * metadata, so the 5.1 check refused every Entra sign-in (k11 recette).
     */
    public static function isEntra(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === 'login.microsoftonline.com' || str_ends_with($host, '.login.microsoftonline.com');
    }
}
