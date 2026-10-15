<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Identity;

use Easy\Http\Message\StatusCode;
use Microsoft\Application\Security\MicrosoftOidcMetadata;
use Microsoft\Application\Security\MicrosoftOidcMetadataProviderInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use RuntimeException;

final class MicrosoftOidcMetadataClient implements MicrosoftOidcMetadataProviderInterface
{
    private const DISCOVERY_URL = 'https://login.microsoftonline.com/organizations/v2.0/.well-known/openid-configuration';
    private ?MicrosoftOidcMetadata $cached = null;
    private int $cachedUntil = 0;

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private int $cacheTtlSeconds = 900,
    ) {
        if ($this->cacheTtlSeconds < 60 || $this->cacheTtlSeconds > 3600) {
            throw new \InvalidArgumentException('Microsoft OIDC metadata cache TTL is out of bounds.');
        }
    }

    public function get(bool $forceRefresh = false): MicrosoftOidcMetadata
    {
        if (!$forceRefresh && $this->cached !== null && time() < $this->cachedUntil) {
            return $this->cached;
        }

        $configuration = $this->fetchJson(self::DISCOVERY_URL);
        $issuer = $configuration['issuer'] ?? null;
        $jwksUri = $configuration['jwks_uri'] ?? null;
        if (!is_string($issuer) || !is_string($jwksUri)) {
            throw new RuntimeException('Microsoft OIDC metadata is incomplete.');
        }
        if ($issuer !== 'https://login.microsoftonline.com/{tenantid}/v2.0') {
            throw new RuntimeException('Microsoft OIDC issuer template is not trusted.');
        }
        $this->assertMicrosoftUrl($jwksUri);

        $jwks = $this->fetchJson($jwksUri);
        if (!isset($jwks['keys']) || !is_array($jwks['keys']) || $jwks['keys'] === []) {
            throw new RuntimeException('Microsoft OIDC signing keys are unavailable.');
        }

        $this->cached = new MicrosoftOidcMetadata($issuer, $jwks);
        $this->cachedUntil = time() + $this->cacheTtlSeconds;
        return $this->cached;
    }

    /** @return array<string,mixed> */
    private function fetchJson(string $url): array
    {
        $this->assertMicrosoftUrl($url);
        $response = $this->client->sendRequest(
            $this->requestFactory->createRequest('GET', $url)
                ->withHeader('Accept', 'application/json')
        );
        if ($response->getStatusCode() !== StatusCode::OK->value) {
            throw new RuntimeException('Microsoft OIDC metadata endpoint is unavailable.');
        }
        $payload = json_decode($response->getBody()->getContents(), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Microsoft OIDC metadata response is invalid.');
        }
        return $payload;
    }

    private function assertMicrosoftUrl(string $url): void
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'login.microsoftonline.com'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
        ) {
            throw new RuntimeException('Untrusted Microsoft OIDC URL.');
        }
    }
}
