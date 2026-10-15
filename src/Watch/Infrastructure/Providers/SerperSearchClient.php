<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\Psr18Client;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Infrastructure\Security\WatchFetchPolicy;

final class SerperSearchClient
{
    private const ENDPOINT = 'https://google.serper.dev/search';
    private ClientInterface $client;

    public function __construct(
        ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private WatchFetchPolicy $fetchPolicy,
        #[Inject('option.serper.api_key')]
        private ?string $apiKey = null,
    ) {
        $this->client = $client instanceof Psr18Client
            ? $client->withOptions([
                'timeout' => WatchFetchPolicy::TOTAL_TIMEOUT_SECONDS,
                'max_duration' => WatchFetchPolicy::TOTAL_TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ])
            : $client;
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    /** @return array<string,mixed> */
    public function search(WatchDiscoveryRequest $input): array
    {
        $request = $this->requestFactory
            ->createRequest('POST', self::ENDPOINT)
            ->withHeader('X-Api-Key', trim((string) $this->apiKey))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream(json_encode([
                'q' => trim($input->query),
                'hl' => $input->language,
                'gl' => $input->country,
                'num' => $input->maxResults,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $error) {
            throw new WatchProviderException(
                'Serper request failed before receiving a response.',
                previous: $error,
            );
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new WatchProviderException(
                $status === 429
                    ? 'Serper rate limit reached.'
                    : 'Serper request failed with HTTP ' . $status . '.',
            );
        }
        $body = $response->getBody();
        $this->fetchPolicy->assertResponse(
            $response->getHeaderLine('Content-Type'),
            $body->getSize(),
        );
        $contents = $body->getContents();
        $this->fetchPolicy->assertReceivedBytes(strlen($contents));
        try {
            $payload = json_decode(
                $contents,
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $error) {
            throw new WatchProviderException(
                'Serper returned invalid JSON.',
                previous: $error,
            );
        }
        if (!is_array($payload)) {
            throw new WatchProviderException(
                'Serper returned an invalid payload.',
            );
        }

        return $payload;
    }
}
