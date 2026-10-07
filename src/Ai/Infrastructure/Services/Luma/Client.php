<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Easy\Container\Attributes\Inject;
use Http\Message\MultipartStream\MultipartStreamBuilder;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function safe_json_encode;

class Client
{
    private const BASE_URL = 'https://api.lumalabs.ai/';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.luma.api_key')]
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
        array $body = [],
        array $params = [],
        array $headers = []
    ): ResponseInterface {
        $path = self::BASE_URL . ltrim($this->assertRelativePath($path), '/');

        $req = $this->requestFactory
            ->createRequest($method, $path)
            ->withHeader('Authorization', 'Bearer ' . $this->apiKey)
            ->withHeader('Content-Type', 'application/json');

        if ($params) {
            $req = $req->withUri(
                $req->getUri()->withQuery(http_build_query($params))
            );
        }

        foreach ($headers as $key => $value) {
            if (in_array(strtolower((string) $key), ['authorization', 'host'], true)) {
                throw new InvalidArgumentException('Protected provider headers cannot be overridden.');
            }
            $req = $req->withHeader($key, $value);
        }

        $isMultiPart = false;
        $contentType = $req->getHeaderLine('Content-Type');
        if (str_starts_with($contentType, 'multipart/')) {
            $isMultiPart = true;
        }

        if ($isMultiPart) {
            $builder = new MultipartStreamBuilder($this->streamFactory);

            foreach ($body as $key => $value) {
                $builder->addResource($key, $value);
            }

            $multipartStream = $builder->build();
            $boundary = $builder->getBoundary();

            $req = $req
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary)
                ->withBody($multipartStream);
        } elseif ($body) {
            $req = $req
                ->withBody($this->streamFactory->createStream(
                    safe_json_encode($body)
                ));
        }

        $resp = $this->client->sendRequest($req);


        $code = $resp->getStatusCode();
        if ($code === 401) {
            throw new ApiException('Incorrect Luma API key provided. Please contact your workspace owner.');
        } elseif ($code < 200 || $code >= 300) {
            $contents = ProviderResponseReader::read(
                $resp,
                allowEmpty: true,
            );
            $body = json_decode($contents);

            // "detail" is a string or an object with a message (C2-23): a
            // quota answer used to crash the exception itself.
            $detail = $body->detail ?? null;
            $detail = is_object($detail) ? ($detail->message ?? null) : $detail;
            $msg = is_string($detail) && $detail !== ''
                ? $detail
                : ($body ? 'Unexpected error occurred while communicating with Luma API' : $contents);
            throw new ApiException((string) $msg . ' // ' . $code);
        }

        return $resp;
    }

    private function assertRelativePath(string $path): string
    {
        $path = trim($path);
        $parts = parse_url($path);
        if (
            $path === ''
            || !is_array($parts)
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path)
        ) {
            throw new InvalidArgumentException('Provider API paths must be relative.');
        }

        foreach (explode('/', rawurldecode((string) ($parts['path'] ?? ''))) as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException('Provider API path traversal is not allowed.');
            }
        }

        return $path;
    }
}
