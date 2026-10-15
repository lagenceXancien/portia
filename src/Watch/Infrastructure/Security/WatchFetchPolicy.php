<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Security;

final class WatchFetchPolicy
{
    public const MAX_RESPONSE_BYTES = 5_242_880;
    public const CONNECT_TIMEOUT_SECONDS = 5.0;
    public const TOTAL_TIMEOUT_SECONDS = 30.0;

    private const ALLOWED_CONTENT_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'application/json',
        'text/plain',
        'text/markdown',
        'application/pdf',
        'application/rss+xml',
        'application/atom+xml',
    ];

    public function assertResponse(?string $contentType, ?int $contentLength): void
    {
        $mediaType = strtolower(trim(explode(';', (string) $contentType, 2)[0]));
        if ($mediaType === '' || !in_array($mediaType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new WatchSecurityException('Unsupported web content type.');
        }
        if ($contentLength !== null && ($contentLength < 0 || $contentLength > self::MAX_RESPONSE_BYTES)) {
            throw new WatchSecurityException('Web response exceeds the permitted size.');
        }
    }

    public function assertReceivedBytes(int $bytes): void
    {
        if ($bytes < 0 || $bytes > self::MAX_RESPONSE_BYTES) {
            throw new WatchSecurityException('Web response exceeds the permitted size.');
        }
    }
}
