<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Config;

use RuntimeException;

/**
 * The event server is off by default. Turned on, the application refuses to start with a key that can be
 * guessed, a public address that is not encrypted, or a server API reachable where subscribers connect.
 */
final class RealtimeConfigurationGuard
{
    private const MINIMUM_KEY_BYTES = 32;

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** A name or an IPv4 address in letters, digits, dots, hyphens and underscores, or an IPv6 address. */
    private const PLAIN_HOST = '/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])$/D';

    public static function assertSafe(
        bool $enabled,
        string $apiUrl,
        string $apiKey,
        string $streamUrl,
        string $jwtToken,
    ): void {
        if (!$enabled) {
            return;
        }

        if (strlen($apiKey) < self::MINIMUM_KEY_BYTES) {
            self::refuse('REALTIME_API_KEY must hold at least 32 bytes.');
        }

        if (hash_equals($jwtToken, $apiKey)) {
            self::refuse('REALTIME_API_KEY must not reuse JWT_TOKEN.');
        }

        $stream = self::origin($streamUrl, 'REALTIME_STREAM_URL');
        if ($stream['scheme'] !== 'https' && !in_array($stream['host'], self::LOOPBACK_HOSTS, true)) {
            self::refuse('REALTIME_STREAM_URL must use https.');
        }

        if (self::isWhereSubscribersConnect(self::origin($apiUrl, 'REALTIME_API_URL'), $stream)) {
            self::refuse('REALTIME_API_URL must be an internal address, not the one subscribers connect to.');
        }

        // The method called is added at the end of this address: after a "?" or a "#" it is no longer a
        // path, and what opens the address refuses a backslash.
        if (strpbrk($apiUrl, '?#\\') !== false) {
            self::refuse('REALTIME_API_URL must end with its path, without a query, a fragment or a backslash.');
        }
    }

    /**
     * A public name leads to the public interface on every port: only a machine that is its own
     * public address may reach the server API under the name subscribers use, on another port.
     *
     * @param array{scheme: string, host: string, port: int} $api
     * @param array{scheme: string, host: string, port: int} $stream
     */
    private static function isWhereSubscribersConnect(array $api, array $stream): bool
    {
        if (!in_array($stream['host'], self::LOOPBACK_HOSTS, true)) {
            return $api['host'] === $stream['host'];
        }

        // This machine answers to several names.
        return in_array($api['host'], self::LOOPBACK_HOSTS, true) && $api['port'] === $stream['port'];
    }

    /** @return array{scheme: string, host: string, port: int} */
    private static function origin(string $url, string $variable): array
    {
        // A space or a control character is dropped or rewritten, by each reader in its own way.
        $parts = preg_match('/[\x00-\x20\x7f]/', $url) ? false : parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        // "example.com." is example.com.
        $host = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');

        // Port 0 is no port: what opens the address falls back on the port of the scheme.
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || ($parts['port'] ?? null) === 0) {
            self::refuse($variable . ' must be an http(s) URL.');
        }

        // Credentials, a backslash, an encoded or a non-ASCII character are not read the same way by
        // everything that opens the address: the host checked here might not be the host reached.
        if (isset($parts['user']) || !preg_match(self::PLAIN_HOST, $host)) {
            self::refuse($variable . ' must name its host plainly, without credentials.');
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
        ];
    }

    private static function refuse(string $reason): never
    {
        throw new RuntimeException('Unsafe realtime configuration: ' . $reason);
    }
}
