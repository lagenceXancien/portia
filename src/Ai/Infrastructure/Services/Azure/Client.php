<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Azure;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class Client
{
    private const BASE_DOMAIN = 'tts.speech.microsoft.com';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.azure.speech.region')]
        private ?string $region = null,
        #[Inject('option.azure.speech.api_key')]
        private ?string $apiKey = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     */
    public function sendRequest(
        string $method,
        string $path,
        string|array $body = [],
        array $params = [],
        array $headers = []
    ): ResponseInterface {
        if (!$this->apiKey) {
            throw new ClientException('Azure API key is not set');
        }

        $request = $this->requestFactory
            ->createRequest($method, $this->baseUrl() . $this->path($path))
            ->withHeader('Ocp-Apim-Subscription-Key', $this->apiKey);
        $request = $this->withBody($request, $body);
        $request = $this->withQuery($request, $params);
        $request = $this->withHeaders($request, $headers);

        return $this->client->sendRequest($request);
    }

    private function baseUrl(): string
    {
        $region = strtolower(trim((string) $this->region));
        if (preg_match('/\A[a-z0-9]{2,32}\z/D', $region) !== 1) {
            throw new InvalidArgumentException('Invalid Azure Speech region.');
        }

        return 'https://' . $region . '.' . self::BASE_DOMAIN;
    }

    private function path(string $path): string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('Invalid Azure Speech path.');
        }

        return $path;
    }

    private function withBody(
        RequestInterface $request,
        string|array $body,
    ): RequestInterface {
        if ($body) {
            return $request
                ->withBody($this->streamFactory->createStream(
                    is_array($body) ? json_encode($body) : $body
                ));
        }

        return $request;
    }

    private function withQuery(
        RequestInterface $request,
        array $params,
    ): RequestInterface {
        if ($params) {
            return $request->withUri(
                $request->getUri()->withQuery(http_build_query($params))
            );
        }

        return $request;
    }

    private function withHeaders(
        RequestInterface $request,
        array $headers,
    ): RequestInterface {
        foreach ($headers as $key => $value) {
            if ($this->isProtectedHeader((string) $key)) {
                throw new InvalidArgumentException(
                    'Protected Azure headers cannot be overridden.',
                );
            }
            $request = $request->withHeader($key, $value);
        }

        return $request;
    }

    private function isProtectedHeader(string $header): bool
    {
        return in_array(strtolower($header), [
            'authorization',
            'host',
            'ocp-apim-subscription-key',
        ], true);
    }
}
