<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use JsonException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Implements Fal's documented ED25519 webhook verification protocol.
 *
 * @see https://fal.ai/docs/documentation/model-apis/inference/webhooks
 */
final class WebhookSignatureVerifier
{
    private const JWKS_URL = 'https://rest.fal.ai/.well-known/jwks.json';
    private const MAX_CLOCK_SKEW_SECONDS = 300;
    private const JWKS_CACHE_SECONDS = 86400;
    private const JWKS_REFRESH_SECONDS = 82800;
    private const MAX_JWKS_BYTES = 64 * 1024;
    private const CACHE_KEY = 'security.fal_webhook.jwks.v1';

    /** @var null|list<string> Raw ED25519 public keys. */
    private ?array $publicKeys = null;
    private int $publicKeysFetchedAt = 0;

    public function __construct(
        private PublicHttpFetcher $fetcher,
        private CacheInterface $cache,
    ) {
    }

    public function prevalidateHeaders(
        ServerRequestInterface $request,
        ?int $now = null,
    ): void {
        $this->validatedHeaders($request, $now);
    }

    public function verify(
        ServerRequestInterface $request,
        string $rawBody,
        ?int $now = null,
    ): VerifiedWebhook {
        [$requestId, $userId, $timestamp, $signatureHex, $timestampValue] =
            $this->validatedHeaders($request, $now);
        $now ??= time();

        $signature = hex2bin($signatureHex);
        if (!is_string($signature)) {
            throw new InvalidWebhookSignatureException('Invalid Fal webhook signature encoding.');
        }

        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new InvalidWebhookSignatureException('ED25519 verification is unavailable.');
        }

        $message = implode("\n", [
            $requestId,
            $userId,
            $timestamp,
            hash('sha256', $rawBody),
        ]);

        foreach ($this->getPublicKeys($now) as $publicKey) {
            if (sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
                return new VerifiedWebhook(
                    $requestId,
                    $userId,
                    $timestampValue,
                    hash('sha256', implode("\n", [
                        $requestId,
                        $userId,
                        hash('sha256', $rawBody),
                    ])),
                );
            }
        }

        throw new InvalidWebhookSignatureException('Invalid Fal webhook signature.');
    }

    /** @return list<string> */
    private function getPublicKeys(int $now): array
    {
        if (
            $this->publicKeys !== null
            && $now >= $this->publicKeysFetchedAt
            && $now - $this->publicKeysFetchedAt < self::JWKS_CACHE_SECONDS
        ) {
            return $this->publicKeys;
        }

        $cached = $this->readCachedKeys();
        if (
            $cached !== null
            && $now >= $cached['fetched_at']
            && $now - $cached['fetched_at'] < self::JWKS_REFRESH_SECONDS
        ) {
            $this->publicKeys = $cached['keys'];
            $this->publicKeysFetchedAt = $cached['fetched_at'];
            return $this->publicKeys;
        }

        try {
            $response = $this->fetcher->fetch(
                self::JWKS_URL,
                self::MAX_JWKS_BYTES,
                0,
                ['rest.fal.ai'],
                true,
            );
        } catch (Throwable $error) {
            if (
                $cached !== null
                && $now >= $cached['fetched_at']
                && $now - $cached['fetched_at'] < self::JWKS_CACHE_SECONDS
            ) {
                $this->publicKeys = $cached['keys'];
                $this->publicKeysFetchedAt = $cached['fetched_at'];
                return $this->publicKeys;
            }

            throw new InvalidWebhookSignatureException(
                'Unable to load Fal webhook verification keys.',
                previous: $error,
            );
        }

        $contentType = strtolower(trim(strtok($response->contentType, ';') ?: ''));
        if (!in_array($contentType, ['application/json', 'application/jwk-set+json'], true)) {
            throw new InvalidWebhookSignatureException('Fal JWKS returned an unexpected content type.');
        }

        try {
            $payload = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidWebhookSignatureException(
                'Fal JWKS is not valid JSON.',
                previous: $error,
            );
        }

        $keys = [];
        foreach (is_array($payload['keys'] ?? null) ? $payload['keys'] : [] as $key) {
            if (
                !is_array($key)
                || ($key['kty'] ?? null) !== 'OKP'
                || ($key['crv'] ?? null) !== 'Ed25519'
                || !is_string($key['x'] ?? null)
            ) {
                continue;
            }

            $decoded = $this->decodeBase64Url($key['x']);
            if (
                is_string($decoded)
                && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            ) {
                $keys[] = $decoded;
            }
        }

        if ($keys === []) {
            throw new InvalidWebhookSignatureException('Fal JWKS did not contain a usable key.');
        }

        $this->publicKeys = array_values(array_unique($keys));
        $this->publicKeysFetchedAt = $now;
        $this->writeCachedKeys($this->publicKeys, $now);

        return $this->publicKeys;
    }

    /**
     * @return array{
     *     fetched_at:int,
     *     keys:list<string>
     * }|null
     */
    private function readCachedKeys(): ?array
    {
        try {
            $value = $this->cache->get(self::CACHE_KEY);
        } catch (Throwable $error) {
            throw new InvalidWebhookSignatureException(
                'Fal webhook verification cache is unavailable.',
                previous: $error,
            );
        }

        if (
            !is_array($value)
            || !is_int($value['fetched_at'] ?? null)
            || $value['fetched_at'] < 1
        ) {
            return null;
        }

        $keys = [];
        foreach (is_array($value['keys'] ?? null) ? $value['keys'] : [] as $key) {
            if (!is_string($key)) {
                continue;
            }
            $decoded = base64_decode($key, true);
            if (
                is_string($decoded)
                && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            ) {
                $keys[] = $decoded;
            }
        }

        if ($keys === []) {
            return null;
        }

        return [
            'fetched_at' => $value['fetched_at'],
            'keys' => array_values(array_unique($keys)),
        ];
    }

    /** @param list<string> $keys */
    private function writeCachedKeys(array $keys, int $fetchedAt): void
    {
        try {
            $stored = $this->cache->set(self::CACHE_KEY, [
                'fetched_at' => $fetchedAt,
                'keys' => array_map('base64_encode', $keys),
            ], self::JWKS_CACHE_SECONDS);
        } catch (Throwable $error) {
            throw new InvalidWebhookSignatureException(
                'Fal webhook verification cache is unavailable.',
                previous: $error,
            );
        }

        if (!$stored) {
            throw new InvalidWebhookSignatureException(
                'Fal webhook verification cache could not be updated.'
            );
        }
    }

    /**
     * @return array{string,string,string,string,int}
     */
    private function validatedHeaders(
        ServerRequestInterface $request,
        ?int $now,
    ): array {
        $requestId = trim($request->getHeaderLine('X-Fal-Webhook-Request-Id'));
        $userId = trim($request->getHeaderLine('X-Fal-Webhook-User-Id'));
        $timestamp = trim($request->getHeaderLine('X-Fal-Webhook-Timestamp'));
        $signatureHex = trim($request->getHeaderLine('X-Fal-Webhook-Signature'));

        if (
            $requestId === ''
            || $userId === ''
            || $timestamp === ''
            || $signatureHex === ''
        ) {
            throw new InvalidWebhookSignatureException(
                'Missing Fal webhook signature headers.'
            );
        }

        if (
            strlen($requestId) > 512
            || strlen($userId) > 512
            || preg_match('/[\x00-\x1F\x7F]/', $requestId . $userId)
        ) {
            throw new InvalidWebhookSignatureException(
                'Invalid Fal webhook identity headers.'
            );
        }

        if (strlen($timestamp) > 20 || !ctype_digit($timestamp)) {
            throw new InvalidWebhookSignatureException('Invalid Fal webhook timestamp.');
        }

        $timestampValue = (int) $timestamp;
        $now ??= time();
        if (abs($now - $timestampValue) > self::MAX_CLOCK_SKEW_SECONDS) {
            throw new InvalidWebhookSignatureException('Expired Fal webhook timestamp.');
        }

        if (strlen($signatureHex) !== 128 || !ctype_xdigit($signatureHex)) {
            throw new InvalidWebhookSignatureException(
                'Invalid Fal webhook signature format.'
            );
        }

        return [
            $requestId,
            $userId,
            $timestamp,
            $signatureHex,
            $timestampValue,
        ];
    }

    private function decodeBase64Url(string $value): string|false
    {
        $value = strtr(trim($value), '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        return base64_decode($value, true);
    }
}
