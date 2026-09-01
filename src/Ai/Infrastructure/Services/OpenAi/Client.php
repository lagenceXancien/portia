<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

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
use RuntimeException;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokKeyContext;

use function safe_json_encode;

class Client
{
    private string $baseUrl = 'https://api.openai.com/';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private AuthenticatedProviderRequestPolicy $requestPolicy,
        #[Inject('option.openai.api_secret_key')]
        private ?string $apiKey = null,
        private ?ByokKeyContext $byokKeyContext = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws ApiException
     * @throws RuntimeException
     */
    public function sendRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = [],
        int $attempt = 0,
    ): ResponseInterface {
        $this->requestPolicy->assertHeaders($headers);
        $url = $this->requestPolicy->fixedOriginUrl(
            $this->baseUrl,
            $path,
        );

        $req = $this->requestFactory
            ->createRequest($method, $url)
            ->withHeader(
                'Authorization',
                'Bearer ' . ($this->customApiKey() ?: $this->apiKey)
            )
            ->withHeader('Content-Type', 'application/json');

        if ($params) {
            $req = $req->withUri(
                $req->getUri()->withQuery(http_build_query($params))
            );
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

            foreach ($body as $key => $value) {
                $options = [];
                if (is_array($value) && array_key_exists('resource', $value)) {
                    $options = array_intersect_key(
                        $value,
                        array_flip(['filename', 'headers'])
                    );
                    $value = $value['resource'];
                }

                $builder->addResource($key, $value, $options);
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
            throw new ApiException('Incorrect OpenAI API key provided. Please contact your workspace owner.');
        } elseif ($code === 429) {
            if ($attempt >= 3) {
                throw new ApiException('OpenAI API rate limit exceeded. Please try again later.');
            }

            $tokensLeft = $resp->getHeaderLine('x-ratelimit-remaining-tokens');

            $wait = $resp->getHeaderLine('Retry-After');
            if ($wait === '') {
                $wait = $tokensLeft === '0'
                    ? $resp->getHeaderLine('x-ratelimit-reset-tokens')
                    : $resp->getHeaderLine('x-ratelimit-reset-requests');
            }
            $wait = $this->retryDelaySeconds($wait, $attempt);

            if ($wait > 30) {
                throw new ApiException('OpenAI API rate limit exceeded. Please try again later.');
            }

            if ($wait > 0) {
                sleep($wait);
            }
            return $this->sendRequest(
                $method,
                $path,
                $body,
                $params,
                $headers,
                $attempt + 1
            );
        } elseif ($code !== 200) {
            $contents = $resp->getBody()->getContents();
            $body = json_decode($contents);

            $msg = $body
                ? ($body->error->message
                    ?? $body->error->code
                    ?? 'Unexpected error occurred while communicating with OpenAI API')
                : $contents;
            throw new ApiException($msg);
        }

        return $resp;
    }

    private function retryDelaySeconds(string $value, int $attempt): int
    {
        $value = trim($value);
        if ($value === '') {
            return min(30, 2 ** $attempt);
        }

        if (is_numeric($value)) {
            return max(0, (int) ceil((float) $value));
        }

        if (preg_match('/^(\d+(?:\.\d+)?)ms$/i', $value, $matches)) {
            return max(0, (int) ceil((float) $matches[1] / 1000));
        }

        if (
            preg_match(
                '/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/i',
                $value,
                $matches
            )
        ) {
            return ((int) ($matches[1] ?? 0) * 3600)
                + ((int) ($matches[2] ?? 0) * 60)
                + (int) ($matches[3] ?? 0);
        }

        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            return max(0, $timestamp - time());
        }

        return min(30, 2 ** $attempt);
    }

    public function hasCustomKey(): bool
    {
        return $this->customApiKey() !== null;
    }

    private function customApiKey(): ?string
    {
        return $this->byokKeyContext?->get(ByokProvider::OpenAI);
    }
}
