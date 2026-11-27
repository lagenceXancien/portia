<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ElevenLabs;

use Ai\Domain\Exceptions\ApiException;
use Easy\Container\Attributes\Inject;
use Http\Message\MultipartStream\MultipartStreamBuilder;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\Psr18Client;

class Client
{
    private const BASE_URL = "https://api.elevenlabs.io/v1";

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,

        #[Inject('option.elevenlabs.api_key')]
        private ?string $apiKey = null
    ) {}

    /**
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     */
    public function sendRequest(
        string $method,
        string $path,
        array $data = [],
        array $headers = [],
        ?int $timeout = null,
    ): ResponseInterface {
        $req = $this->requestFactory->createRequest(
            $method,
            self::BASE_URL . $path
        );

        $req = $req->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');

        if ($this->apiKey) {
            $req = $req->withHeader('xi-api-key', $this->apiKey);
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
                // A list sends one part per item under the same name (keyterms).
                if (is_array($value) && array_is_list($value)) {
                    foreach ($value as $item) {
                        $builder->addResource($key, (string) $item);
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

            $multipartStream = $builder->build();
            $boundary = $builder->getBoundary();

            $req = $req
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary)
                ->withBody($multipartStream);
        } else if ($data) {
            $stream = $req->getBody();
            $stream->write(json_encode($data));
            $req = $req->withBody($stream);
        }

        // A long meeting is heard in one request: up to a few minutes without a byte.
        $client = $timeout !== null && $this->client instanceof Psr18Client
            ? $this->client->withOptions(['timeout' => $timeout, 'max_duration' => 2 * $timeout])
            : $this->client;

        return self::assertSucceeded($client->sendRequest($req));
    }

    /**
     * A refusal, a quota or a provider failure is reported instead of
     * being handed on as if it were audio or a voice list (C2-23).
     */
    private static function assertSucceeded(ResponseInterface $resp): ResponseInterface
    {
        $code = $resp->getStatusCode();
        if ($code === 401) {
            throw new ApiException('Incorrect ElevenLabs API key provided. Please contact your workspace owner.');
        }

        if ($code < 200 || $code >= 300) {
            throw new ApiException(self::errorMessage($code, (string) $resp->getBody()));
        }

        return $resp;
    }

    /** The provider's explanation, bounded, without any header or key. */
    private static function errorMessage(int $code, string $contents): string
    {
        $body = json_decode(substr($contents, 0, 4_096));
        $detail = $body->detail ?? null;
        $message = is_object($detail) ? ($detail->message ?? null) : $detail;
        $message = is_string($message) && trim($message) !== '' ? trim($message) : null;

        $detail = $message ? ' // ' . $message : '';

        return $code === 429
            ? 'ElevenLabs quota exceeded or rate limit reached' . $detail . ' // ' . $code
            : 'Unexpected error occurred while communicating with ElevenLabs API' . $detail . ' // ' . $code;
    }
}
