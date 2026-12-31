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
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokKeyContext;

use function safe_json_encode;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) One provider's transport: requests, multipart bodies,
 * rate limits, custom keys, and its calls at once (27/10) belong together.
 */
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
        private ?\Ai\Application\Services\ProviderAlerts $alerts = null,
        private ?HttpClientInterface $http = null,
    ) {
    }

    /**
     * Several multipart calls to one path at once, each answering in its own time: the parts of a long
     * meeting, ten minutes of listening each one after the other (27/10). A call that fails is sent
     * again alone, where rate limits and errors are handled.
     *
     * @param list<array<string,mixed>> $bodies
     * @return list<string> each answer's body, in order
     */
    public function sendConcurrently(string $path, array $bodies, int $timeout): array
    {
        $headers = ['Content-Type' => 'multipart/form-data'];
        $alone = fn (array $body): string => $this->sendRequest('POST', $path, $body, [], $headers, 0, $timeout)
            ->getBody()->getContents();
        if ($this->http === null) {
            return array_map($alone, $bodies);
        }
        $url = $this->requestPolicy->fixedOriginUrl($this->baseUrl, $path);
        $responses = [];
        foreach ($bodies as $body) {
            [$stream, $boundary] = $this->multipart($body);
            $responses[] = $this->http->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . ($this->customApiKey() ?: $this->apiKey),
                    'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
                ],
                'body' => (string) $stream,
                'timeout' => $timeout,
            ]);
        }
        // Every status read first (16/12): a refused part's error unwound past the others, and each of those still
        // unread threw its own « HTTP 400 » on the way out, burying OpenAI's reason under ten generic errors (a 500).
        $codes = array_map(static fn ($response): int => $response->getStatusCode(), $responses);
        $answers = [];
        foreach ($responses as $i => $response) {
            $answers[] = $codes[$i] === 200 ? $response->getContent() : $alone($bodies[$i]);
        }

        return $answers;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0: \Psr\Http\Message\StreamInterface, 1: string}
     */
    private function multipart(array $body): array
    {
        $builder = new MultipartStreamBuilder($this->streamFactory);
        foreach ($body as $key => $value) {
            // A list sends one part per item under the same name (known_speaker_names[]...).
            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) {
                    // A stream (a reference image) goes through as it is.
                    $builder->addResource($key, is_resource($item) ? $item : (string) $item);
                }
                continue;
            }
            $options = [];
            if (is_array($value) && array_key_exists('resource', $value)) {
                $options = array_intersect_key($value, array_flip(['filename', 'headers']));
                $value = $value['resource'];
            }
            $builder->addResource($key, $value, $options);
        }

        return [$builder->build(), $builder->getBoundary()];
    }

    /**
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws ApiException
     * @throws RuntimeException
     */
    /** Seconds without a byte for a call that answers in one block (image, transcription). */
    public const BLOCK_ANSWER_TIMEOUT = 300;

    public function sendRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = [],
        int $attempt = 0,
        ?int $timeout = null,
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
            [$multipartStream, $boundary] = $this->multipart($body);

            $req = $req
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary)
                ->withBody($multipartStream);
        } elseif ($body) {
            $req = $req
                ->withBody($this->streamFactory->createStream(
                    safe_json_encode($body)
                ));
        }

        // A call that answers in one block (an image, a transcription) is
        // silent until it is done: it may wait longer than the two-minute
        // idle limit every other provider call keeps (C2-23).
        $client = $timeout !== null && $this->client instanceof Psr18Client
            ? $this->client->withOptions(['timeout' => $timeout])
            : $this->client;
        $resp = $client->sendRequest($req);

        $code = $resp->getStatusCode();
        if ($code === 401) {
            throw new ApiException('The OpenAI API key is incorrect. Contact your workspace owner.');
        } elseif ($code === 429) {
            // 22/09 : le compte n'avait plus de crédit ; trois attentes suivies de
            // « réessayez dans un instant » laissaient croire à un simple débit.
            $error = json_decode((string) $resp->getBody(), true)['error'] ?? [];
            if (($error['type'] ?? null) === 'insufficient_quota' || ($error['code'] ?? null) === 'insufficient_quota') {
                if ($this->hasCustomKey()) {
                    throw new \Ai\Domain\Exceptions\ProviderQuotaExhaustedException('The OpenAI account linked to your key is out of credit.');
                }
                $this->alerts?->exhausted('openai', (string) ($error['message'] ?? 'insufficient_quota'));
                throw new \Ai\Domain\Exceptions\ProviderQuotaExhaustedException();
            }

            if ($attempt >= 3) {
                throw new ApiException('OpenAI is rate-limiting requests. Try again in a moment.');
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
                throw new ApiException('OpenAI is rate-limiting requests. Try again in a moment.');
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
                $attempt + 1,
                $timeout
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
