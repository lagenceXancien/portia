<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * The protocol revisions this client speaks, and the error codes that tell
 * them apart.
 *
 * Modern revisions (2026-07-28 onward) are stateless: every request carries
 * its version. Legacy revisions (2025-11-25 and earlier) open with an
 * initialize handshake. Each list is newest first -- the order a version is
 * offered in.
 */
final class ProtocolVersions
{
    /** @var list<string> */
    public const MODERN = ['2026-07-28'];

    /**
     * 2025-03-26 is the first revision with Streamable HTTP; the one before
     * it spoke only the deprecated two-endpoint transport.
     *
     * @var list<string>
     */
    public const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public const HEADER_MISMATCH = -32020;
    public const MISSING_REQUIRED_CLIENT_CAPABILITY = -32021;
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;
    public const METHOD_NOT_FOUND = -32601;

    public static function latestModern(): string
    {
        return self::MODERN[0];
    }

    public static function latestLegacy(): string
    {
        return self::LEGACY[0];
    }

    public static function isModern(?string $version): bool
    {
        return in_array($version, self::MODERN, true);
    }

    public static function isLegacy(?string $version): bool
    {
        return in_array($version, self::LEGACY, true);
    }

    /**
     * The newest version in $offered that this client also speaks, from the
     * given list, or null.
     *
     * @param list<string> $offered
     * @param list<string> $ours
     */
    public static function pick(array $offered, array $ours): ?string
    {
        foreach ($ours as $version) {
            if (in_array($version, $offered, true)) {
                return $version;
            }
        }

        return null;
    }
}
