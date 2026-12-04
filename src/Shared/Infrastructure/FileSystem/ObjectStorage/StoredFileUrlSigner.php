<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;

/**
 * Signs the application URL of a stored file for a limited time (US-072).
 * Whoever holds a signed URL may read that one file until it expires; the
 * application only hands such URLs to a caller it has authorized.
 */
final class StoredFileUrlSigner
{
    public const EXPIRES = 'expires';
    public const SIGNATURE = 'signature';

    public function __construct(
        #[Inject('config.storage.url_signing_key')]
        private string $key,
    ) {
        if (strlen($this->key) < 32) {
            throw new InvalidArgumentException('The stored file signing key is too short.');
        }
    }

    /** Query string to append to the URL of the file. */
    public function query(string $path, int $ttl, ?DateTimeImmutable $now = null): string
    {
        $expires = ($now ?? new DateTimeImmutable())->getTimestamp() + max(1, $ttl);

        return http_build_query([
            self::EXPIRES => $expires,
            self::SIGNATURE => $this->signature($path, $expires),
        ]);
    }

    /** @param array<string, mixed> $query Query parameters of the request. */
    public function accepts(string $path, array $query, ?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable();
        $expires = $query[self::EXPIRES] ?? null;
        $signature = $query[self::SIGNATURE] ?? null;
        if (!is_string($expires) || !is_string($signature) || !ctype_digit($expires)) {
            return false;
        }

        if ((int) $expires < $now->getTimestamp()) {
            return false;
        }

        return hash_equals($this->signature($path, (int) $expires), $signature);
    }

    private function signature(string $path, int $expires): string
    {
        return hash_hmac('sha256', $expires . "\n" . ltrim($path, '/'), $this->key);
    }
}
