<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\Psr18Client;

final class FirecrawlWebResearchProvider implements WebResearchProviderInterface
{
    private const BASE_URL = 'https://api.firecrawl.dev';
    private const MAX_RESPONSE_BYTES = 10_485_760;
    private ClientInterface $client;

    public function __construct(
        ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.web_research.provider')]
        private ?string $provider = 'firecrawl',
        #[Inject('option.web_research.firecrawl.api_key')]
        private ?string $apiKey = null,
        #[Inject('config.environment')]
        private string $environment = 'prod',
        #[Inject('option.web_research.firecrawl.base_url')]
        private ?string $baseUrl = null,
        private ?\Ai\Application\Services\ProviderAlerts $alerts = null,
    ) {
        $this->client = $client instanceof Psr18Client
            ? $client->withOptions([
                'timeout' => 30.0,
                'max_duration' => 30.0,
                'max_redirects' => 0,
            ])
            : $client;
    }

    public function isConfigured(): bool
    {
        return ($this->provider ?: 'firecrawl') === 'firecrawl'
            && trim((string) $this->apiKey) !== '';
    }

    public function estimateMaximumCredits(string $operation, array $payload = []): int
    {
        return match ($operation) {
            // Firecrawl bills map and scrape as one request unit.
            'map', 'scrape' => 1,
            // Reserve one credit per requested result. This intentionally
            // overestimates Firecrawl search pricing so every result-shaped
            // billing model remains bounded before the request leaves.
            'search' => max(1, min(100, (int) ($payload['limit'] ?? 1))),
            // A crawl is bounded by the page limit supplied to the provider.
            'crawl' => max(1, min(100, (int) ($payload['limit'] ?? 1))),
            // Status polling itself is not a content collection call.
            'crawl_status' => 0,
            default => throw new WebResearchRequestException(
                'Web research provider cannot estimate this operation.'
            ),
        };
    }

    public function search(array $payload): WebResearchResponse
    {
        return $this->send('POST', '/v2/search', $payload);
    }

    public function scrape(array $payload): WebResearchResponse
    {
        return $this->send('POST', '/v2/scrape', $payload);
    }

    public function map(array $payload): WebResearchResponse
    {
        return $this->send('POST', '/v2/map', $payload);
    }

    public function crawl(array $payload): WebResearchResponse
    {
        $idempotencyKey = trim((string) (
            $payload['idempotencyKey']
            ?? ''
        ));
        unset($payload['idempotencyKey']);

        return $this->send(
            'POST',
            '/v2/crawl',
            $payload,
            $idempotencyKey === '' ? null : $idempotencyKey,
        );
    }

    public function crawlStatus(string $jobId): WebResearchResponse
    {
        $jobId = trim($jobId);
        if ($jobId === '') {
            throw new WebResearchRequestException('Missing crawl job id.');
        }

        return $this->send('GET', '/v2/crawl/' . rawurlencode($jobId));
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function send(
        string $method,
        string $path,
        array $payload = [],
        ?string $idempotencyKey = null,
    ): WebResearchResponse {
        if (!$this->isConfigured()) {
            throw new WebResearchRequestException('Web research provider is not configured.');
        }

        $url = $this->resolveBaseUrl() . '/' . ltrim($path, '/');
        $request = $this->requestFactory
            ->createRequest($method, $url)
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json');
        if ($idempotencyKey !== null) {
            $request = $request->withHeader(
                'x-idempotency-key',
                $idempotencyKey,
            );
        }

        if ($payload !== []) {
            $request = $request->withBody($this->streamFactory->createStream(
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ));
        }

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new WebResearchRequestException(
                'Web research request failed before receiving a response.',
                previous: $exception
            );
        }

        return $this->decode($response);
    }

    private function resolveBaseUrl(): string
    {
        if (
            strtolower(trim($this->environment)) !== 'test'
            || trim((string) $this->baseUrl) === ''
        ) {
            return self::BASE_URL;
        }

        $baseUrl = rtrim(trim((string) $this->baseUrl), '/');
        $parts = parse_url($baseUrl);
        if (!is_array($parts)) {
            throw new WebResearchRequestException(
                'Invalid test web research provider URL.'
            );
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (
            !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !in_array($host, ['127.0.0.1', '::1', 'localhost'], true)
        ) {
            throw new WebResearchRequestException(
                'Invalid test web research provider URL.'
            );
        }

        return $baseUrl;
    }

    private function decode(ResponseInterface $response): WebResearchResponse
    {
        $body = $this->readBody($response);
        $status = $this->successfulStatus($response);
        $payload = $this->decodePayload($body, $status);
        $this->assertProviderSuccess($payload, $status);

        return new WebResearchResponse(
            $payload,
            (int) ($payload['creditsUsed'] ?? 0),
            isset($payload['id']) ? (string) $payload['id'] : null,
            isset($payload['warning']) ? (string) $payload['warning'] : null,
        );
    }

    private function readBody(ResponseInterface $response): string
    {
        $stream = $response->getBody();
        $declaredSize = $stream->getSize();
        if ($declaredSize !== null && $declaredSize > self::MAX_RESPONSE_BYTES) {
            throw new WebResearchRequestException(
                'Web research provider response is too large.',
            );
        }

        $body = $stream->getContents();
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new WebResearchRequestException(
                'Web research provider response is too large.',
            );
        }

        return $body;
    }

    private function successfulStatus(ResponseInterface $response): int
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            // An empty account stopped every watch for three days unseen (04/10): tell the admins.
            if ($status === 402) {
                $this->alerts?->exhausted('firecrawl', $this->messageForStatus($status));
            }
            throw new WebResearchRequestException(
                $this->messageForStatus($status),
                $status,
            );
        }

        return $status;
    }

    /**
     * @return array<string,mixed>
     */
    private function decodePayload(string $body, int $status): array
    {
        try {
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebResearchRequestException(
                'Web research provider returned invalid JSON.',
                $status,
                $exception,
            );
        }

        if (!is_array($payload)) {
            throw new WebResearchRequestException(
                'Web research provider returned an invalid payload.',
                $status,
            );
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function assertProviderSuccess(array $payload, int $status): void
    {
        if (($payload['success'] ?? true) === false) {
            throw new WebResearchRequestException(
                (string) (
                    $payload['error']
                    ?? 'Web research provider returned an error.'
                ),
                $status,
            );
        }
    }

    private function messageForStatus(int $status): string
    {
        return match ($status) {
            402 => 'Web research provider credits are exhausted.',
            408 => 'Web research provider timed out.',
            429 => 'Web research provider rate limit reached.',
            default => $status >= 500
                ? 'Web research provider is temporarily unavailable.'
                : 'Web research provider rejected the request.',
        };
    }
}
