<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Class Client
 *
 * Represents a client for making requests to the Paystack API.
 */
class Client
{
    private string $baseUrl = 'https://api.paystack.co';

    /**
     * Client constructor.
     *
     * @param ClientInterface $client The HTTP client implementation.
     * @param RequestFactoryInterface $requestFactory The request factory
     * implementation.
     * @param StreamFactoryInterface $streamFactory The stream factory
     * implementation.
     * @param string|null $clientId The Paystack client ID.
     * @param string|null $secret The Paystack secret key.
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.paystack.client_id')]
        private ?string $clientId = null,
        #[Inject('option.paystack.secret_key')]
        private ?string $secret = null,
        #[Inject('option.paystack.mode')]
        private string $mode = 'test',
        #[Inject('option.paystack.test.secret_key')]
        private ?string $testSecret = null,
        #[Inject('option.paystack.live.secret_key')]
        private ?string $liveSecret = null,
    ) {
    }

    /**
     * Sends a request to the Paystack API.
     *
     * @param string $method The HTTP method (GET, POST, PUT, DELETE, etc.).
     * @param string $path The API endpoint path.
     * @param array $body The request body data.
     * @param array $params The query parameters.
     * @param array $headers The request headers.
     * @return ResponseInterface The API response.
     */
    public function sendRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = []
    ): ResponseInterface {
        $secret = $this->getSecret();
        if ($secret === null) {
            throw new PaymentException('Paystack is not configured');
        }

        if (
            !str_starts_with($path, '/')
            || str_contains($path, "\r")
            || str_contains($path, "\n")
        ) {
            throw new PaymentException('Invalid Paystack API path');
        }

        $req = $this->requestFactory
            ->createRequest($method, $this->baseUrl . $path)
            ->withHeader('Authorization', 'Bearer ' . $secret)
            ->withHeader('Content-Type', 'application/json');

        if ($body) {
            try {
                $encoded = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new PaymentException(
                    'Invalid Paystack request payload',
                    previous: $exception,
                );
            }

            $req = $req
                ->withBody($this->streamFactory->createStream(
                    $encoded
                ));
        }

        if ($params) {
            $req = $req->withUri(
                $req->getUri()->withQuery(http_build_query($params))
            );
        }

        if ($headers) {
            foreach ($headers as $key => $value) {
                $req = $req->withHeader($key, $value);
            }
        }

        return $this->client->sendRequest($req);
    }

    private function getSecret(): ?string
    {
        $secret = $this->mode === 'live'
            ? $this->liveSecret
            : $this->testSecret;

        $secret = trim((string) ($secret ?: $this->secret));

        return $secret === '' ? null : $secret;
    }
}
