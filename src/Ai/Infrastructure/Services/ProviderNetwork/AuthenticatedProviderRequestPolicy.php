<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use InvalidArgumentException;

/**
 * Keeps authenticated provider traffic on its configured API origin.
 *
 * Provider-returned URLs are untrusted data and must go through a dedicated,
 * credential-free fetcher instead of an authenticated API client.
 */
final class AuthenticatedProviderRequestPolicy
{
    private const PROTECTED_HEADERS = [
        'authorization',
        'host',
        'proxy-authorization',
    ];

    public function fixedOriginUrl(
        string $baseUrl,
        string $path,
    ): string {
        return rtrim($baseUrl, '/') . '/'
            . ltrim($this->relativePath($path), '/');
    }

    public function assertHeaders(array $headers): void
    {
        foreach (array_keys($headers) as $header) {
            if (
                in_array(
                    strtolower(trim((string) $header)),
                    self::PROTECTED_HEADERS,
                    true,
                )
            ) {
                throw new InvalidArgumentException(
                    'Protected provider headers cannot be overridden.',
                );
            }
        }
    }

    private function relativePath(string $path): string
    {
        $path = trim($path);
        $parts = parse_url($path);
        if (!is_array($parts) || $this->hasInvalidSyntax($path, $parts)) {
            throw new InvalidArgumentException(
                'Provider API paths must be relative.',
            );
        }

        $this->assertNoTraversal($this->decodedPath($parts));

        return $path;
    }

    /** @param array<string,mixed> $parts */
    private function hasInvalidSyntax(string $path, array $parts): bool
    {
        return $path === ''
            || $this->hasAuthorityComponents($parts)
            || isset($parts['fragment'])
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1;
    }

    /** @param array<string,mixed> $parts */
    private function hasAuthorityComponents(array $parts): bool
    {
        return isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass']);
    }

    /** @param array<string,mixed> $parts */
    private function decodedPath(array $parts): string
    {
        $decodedPath = (string) ($parts['path'] ?? '');
        for ($pass = 0; $pass < 3; $pass++) {
            $decoded = rawurldecode($decodedPath);
            if ($decoded === $decodedPath) {
                break;
            }
            $decodedPath = $decoded;
        }

        return $decodedPath;
    }

    private function assertNoTraversal(string $decodedPath): void
    {
        foreach (explode('/', str_replace('\\', '/', $decodedPath)) as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException(
                    'Provider API path traversal is not allowed.',
                );
            }
        }
    }
}
