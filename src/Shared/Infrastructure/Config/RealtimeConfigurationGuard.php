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
        $onThisMachine = in_array($stream['host'], self::LOOPBACK_HOSTS, true);
        if ($stream['scheme'] !== 'https' && !$onThisMachine) {
            self::refuse('REALTIME_STREAM_URL must use https.');
        }

        // A public name leads to the public interface on every port: only a machine that is its own
        // public address may reach the server API under the name subscribers use, on another port.
        $api = self::origin($apiUrl, 'REALTIME_API_URL');
        if ($api['host'] === $stream['host'] && (!$onThisMachine || $api['port'] === $stream['port'])) {
            self::refuse('REALTIME_API_URL must be an internal address, not the one subscribers connect to.');
        }
    }

    /** @return array{scheme: string, host: string, port: int} */
    private static function origin(string $url, string $variable): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            self::refuse($variable . ' must be an http(s) URL.');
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
