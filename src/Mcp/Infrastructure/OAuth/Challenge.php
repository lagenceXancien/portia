<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

/**
 * The Bearer challenge from a server's WWW-Authenticate header (RFC 6750,
 * RFC 9728 section 5.1): where its sign-in metadata lives, and which scopes
 * the refused request needed.
 *
 * Everything here is what the server chose to say, so it is used only to
 * find and fetch metadata -- through the guarded client -- and to pick
 * scopes; it is never shown as-is.
 */
final class Challenge
{
    private function __construct(
        public readonly ?string $resourceMetadata,
        public readonly ?string $scope,
        public readonly ?string $error,
    ) {
    }

    /**
     * The Bearer challenge in a WWW-Authenticate header value, or null if
     * the header holds none. A header may list several challenges for
     * different schemes; only Bearer's parameters are read.
     */
    public static function fromHeader(string $header): ?self
    {
        $params = self::bearerParams($header);

        if ($params === null) {
            return null;
        }

        $scope = isset($params['scope']) ? trim(preg_replace('/\s+/', ' ', $params['scope']) ?? '') : '';
        $metadata = trim($params['resource_metadata'] ?? '');
        $error = $params['error'] ?? '';

        return new self(
            $metadata === '' ? null : $metadata,
            $scope === '' ? null : $scope,
            preg_match('/^[a-z_]{1,64}$/', $error) ? $error : null
        );
    }

    /** The token lacks a scope the request needed (RFC 6750 section 3.1). */
    public function isInsufficientScope(): bool
    {
        return $this->error === 'insufficient_scope';
    }

    /**
     * @return array<string,string>|null The Bearer challenge's parameters,
     *  keyed in lower case; null if there is no Bearer challenge.
     */
    private static function bearerParams(string $header): ?array
    {
        // A scheme name, or a name=value parameter whose value may be a
        // quoted string with backslash escapes.
        preg_match_all(
            '/\G[\s,]*([A-Za-z0-9!#$%&\'*+.^_`|~-]+)(?:\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^\s,]*))?/',
            $header,
            $matches,
            PREG_SET_ORDER
        );

        $current = null;
        $challenges = [];

        foreach ($matches as $match) {
            if (!isset($match[2])) {
                $current = strtolower($match[1]);
                $challenges[$current] ??= [];
                continue;
            }

            if ($current === null) {
                continue;
            }

            $value = $match[2];

            if (str_starts_with($value, '"')) {
                $value = preg_replace('/\\\\(.)/', '$1', substr($value, 1, -1)) ?? '';
            }

            $challenges[$current][strtolower($match[1])] ??= $value;
        }

        return $challenges['bearer'] ?? null;
    }
}
