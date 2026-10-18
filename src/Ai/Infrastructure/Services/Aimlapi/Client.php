<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Aimlapi;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Easy\Container\Attributes\Inject;
use Http\Message\MultipartStream\MultipartStreamBuilder;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class Client
{
    private const BASE_URL = "https://api.aimlapi.com";

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private AuthenticatedProviderRequestPolicy $requestPolicy,
        #[Inject('option.aimlapi.api_key')]
        private ?string $apiKey = null
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     */
    public function sendRequest(
        string $method,
        string $path,
        array $data = [],
        array $headers = []
    ): ResponseInterface {
        $this->requestPolicy->assertHeaders($headers);
        $path = $this->requestPolicy->fixedOriginUrl(
            self::BASE_URL,
            $path,
        );

        $req = $this->requestFactory->createRequest(
            $method,
            $path
        );

        $req = $req->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');

        if ($this->apiKey) {
            $req = $req->withHeader('Authorization', 'Bearer ' . $this->apiKey);
        }

        foreach ($headers as $key => $value) {
            $req = $req->withHeader($key, $value);
        }

        $isMultiPart = false;
        $contentType = $req->getHeaderLine('Content-Type');
        if (str_starts_with($contentType, 'multipart/')) {
            $isMultiPart = true;
        }

        if ($isMultiPart) {
            $builder = new MultipartStreamBuilder($this->streamFactory);

            foreach ($data as $key => $value) {
                $builder->addResource($key, $value);
            }

            $multipartStream = $builder->build();
            $boundary = $builder->getBoundary();

            $req = $req
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary)
                ->withBody($multipartStream);
        } elseif ($data) {
            $stream = $req->getBody();
            $stream->write(json_encode($data));
            $req = $req->withBody($stream);
        }

        return self::assertSucceeded($this->client->sendRequest($req));
    }

    /** Reported here, before any caller reads the body as a result (C2-23). */
    private static function assertSucceeded(ResponseInterface $resp): ResponseInterface
    {
        $code = $resp->getStatusCode();
        if ($code === 401) {
            throw new ApiException('Incorrect AI/ML API key provided. Please contact your workspace owner.');
        }

        if ($code < 200 || $code >= 300) {
            $body = json_decode(substr((string) $resp->getBody(), 0, 4_096));
            $message = is_string($body->message ?? null) ? ' // ' . trim($body->message) : '';
            $reason = $code === 429
                ? 'AI/ML API quota exceeded or rate limit reached'
                : 'Unexpected error occurred while communicating with AI/ML API';
            throw new ApiException($reason . $message . ' // ' . $code);
        }

        return $resp;
    }
}
