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

final class FirecrawlWebResearchProvider implements WebResearchProviderInterface
{
    private const BASE_URL = 'https://api.firecrawl.dev';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,

        #[Inject('option.web_research.provider')]
        private ?string $provider = 'firecrawl',

        #[Inject('option.web_research.firecrawl.api_key')]
        private ?string $apiKey = null,
    ) {}

    public function isConfigured(): bool
    {
        return ($this->provider ?: 'firecrawl') === 'firecrawl'
            && trim((string) $this->apiKey) !== '';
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
        return $this->send('POST', '/v2/crawl', $payload);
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
    private function send(string $method, string $path, array $payload = []): WebResearchResponse
    {
        if (!$this->isConfigured()) {
            throw new WebResearchRequestException('Web research provider is not configured.');
        }

        $url = self::BASE_URL . '/' . ltrim($path, '/');
        $request = $this->requestFactory
            ->createRequest($method, $url)
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json');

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

    private function decode(ResponseInterface $response): WebResearchResponse
    {
        $body = $response->getBody()->getContents();
        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            throw new WebResearchRequestException(
                $this->messageForStatus($status, $body),
                $status
            );
        }

        try {
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebResearchRequestException(
                'Web research provider returned invalid JSON.',
                $status,
                $exception
            );
        }

        if (!is_array($payload)) {
            throw new WebResearchRequestException('Web research provider returned an invalid payload.', $status);
        }

        if (($payload['success'] ?? true) === false) {
            throw new WebResearchRequestException(
                (string) ($payload['error'] ?? 'Web research provider returned an error.'),
                $status
            );
        }

        return new WebResearchResponse(
            $payload,
            (int) ($payload['creditsUsed'] ?? 0),
            isset($payload['id']) ? (string) $payload['id'] : null,
            isset($payload['warning']) ? (string) $payload['warning'] : null,
        );
    }

    private function messageForStatus(int $status, string $body): string
    {
        return match ($status) {
            402 => 'Web research provider credits are exhausted.',
            408 => 'Web research provider timed out.',
            429 => 'Web research provider rate limit reached.',
            default => $status >= 500
                ? 'Web research provider is temporarily unavailable.'
                : 'Web research provider rejected the request: ' . $body,
        };
    }
}
