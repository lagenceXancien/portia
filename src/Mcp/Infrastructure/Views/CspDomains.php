<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Views;

/**
 * Filters the origins an interface declares it needs, before they go into
 * its frame's Content Security Policy.
 *
 * Only plain origins pass: https (or wss, where connections are meant),
 * optionally with a "*." subdomain wildcard and a port. No bare "*", no
 * paths, no CSP keywords or quotes -- anything that could widen the policy
 * beyond named hosts, or break out of the directive, is dropped. This site's
 * own host never passes: an interface has no business with it.
 */
final class CspDomains
{
    public const MAX = 128;

    private const LABEL = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

    /** Scheme, optional "*." wildcard, host, optional port. */
    private const PATTERN = '#^(https|wss)://(\*\.)?(' . self::LABEL . '\.)*' . self::LABEL . '(:\d{1,5})?/?$#i';

    /**
     * @param mixed $declared What the server sent.
     * @param bool $sockets Whether wss:// origins are meaningful here.
     * @param string|null $ownHost This site's host, never allowed.
     * @return list<string>
     */
    public static function filter(mixed $declared, bool $sockets, ?string $ownHost): array
    {
        if (!is_array($declared)) {
            return [];
        }

        $clean = [];

        foreach ($declared as $origin) {
            if (!is_string($origin) || !preg_match(self::PATTERN, $origin, $m)) {
                continue;
            }

            if ($m[1] === 'wss' && !$sockets) {
                continue;
            }

            $origin = rtrim(strtolower($origin), '/');
            $host = (string) parse_url(str_replace('*.', '', $origin), PHP_URL_HOST);

            if ($ownHost !== null && self::sameSite($host, strtolower($ownHost))) {
                continue;
            }

            $clean[$origin] = true;

            if (count($clean) >= self::MAX) {
                break;
            }
        }

        return array_keys($clean);
    }

    /**
     * The host, or a wildcard over it, would cover this site.
     */
    private static function sameSite(string $host, string $ownHost): bool
    {
        return $host === $ownHost || str_ends_with($ownHost, '.' . $host);
    }
}
