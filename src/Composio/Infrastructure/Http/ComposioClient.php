<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioRequestException;
use Easy\Container\Attributes\Inject;
use JsonException;
use Option\Application\OptionSecretPolicy;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Transport for the Composio REST API.
 *
 * Deliberately untyped per endpoint: the request and response shapes are
 * settled where each call is actually made and can be checked against a real
 * response, rather than guessed here in one place. What this class owns is
 * what every call shares — authentication, the time budget, the size ceiling,
 * and turning a failure into something a caller can branch on.
 *
 * Paths carry their own API version (`/api/v3.1/tools`): Composio versions
 * endpoints independently, so pinning one version for the whole client would
 * be wrong the day one of them moves.
 */
final class ComposioClient
{
    private const BASE_URL = 'https://backend.composio.dev';

    /**
     * A chat turn waits on this call. The shared PSR-18 client allows ten
     * minutes, which is a reasonable ceiling for a background import and an
     * unreasonable one for someone watching an assistant think.
     */
    private const TIMEOUT_SECONDS = 30.0;

    private const MAX_RESPONSE_BYTES = 10_485_760;

    private ClientInterface $client;

    public function __construct(
        ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.composio.api_key')]
        private ?string $apiKey = null,
        #[Inject('config.environment')]
        private string $environment = 'prod',
        #[Inject('option.composio.base_url')]
        private ?string $baseUrl = null,
    ) {
        $this->client = $client instanceof Psr18Client
            ? $client->withOptions([
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ])
            : $client;
    }

    public function isConfigured(): bool
    {
        return $this->key() !== '';
    }

    /**
     * The key, as Composio wants it.
     *
     * Composio's dashboard offers the key as a ready-to-paste environment
     * line — `COMPOSIO_API_KEY=ak_…` — and pasting the whole line into the
     * administration form is the obvious mistake to make. It was made here,
     * and the only symptom was an opaque 401 from a key that looked present.
     * No real key begins with an uppercase identifier followed by `=`, so
     * dropping that prefix costs nothing and spares the next operator the
     * same afternoon.
     */
    private function key(): string
    {
        $key = trim((string) $this->apiKey);

        // The preservation marker is not a key. It reached the option store
        // once, and the only symptom was Composio rejecting an « Invalid API
        // key: __A**ED__ » — a message nobody can act on. Treating it as
        // absent says « Composio is not configured », which is true and
        // points at the right screen.
        if ($key === OptionSecretPolicy::SENTINEL) {
            return '';
        }

        if (preg_match('/^[A-Z][A-Z0-9_]*=(?<key>.+)$/', $key, $matches) === 1) {
            return trim($matches['key']);
        }

        return $key;
    }

    /**
     * @param null|array<string,mixed> $payload
     * @return array<string,mixed> the decoded JSON response
     * @throws ComposioRequestException
     */
    public function request(string $method, string $path, ?array $payload = null): array
    {
        if (!$this->isConfigured()) {
            throw new ComposioRequestException('Composio is not configured.');
        }

        $request = $this->requestFactory
            ->createRequest($method, $this->resolveBaseUrl() . '/' . ltrim($path, '/'))
            ->withHeader('x-api-key', $this->key())
            ->withHeader('Accept', 'application/json');

        if ($payload !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream($this->encode($payload)));
        }

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new ComposioRequestException(
                'The Composio request failed before a response was received.',
                previous: $exception,
            );
        }

        return $this->decode($response);
    }

    /**
     * The bytes of a file sent to the upload address Composio gave (verrou 7, 08/12). The address is signed: no key
     * goes with it. An Azure address wants its blob type said.
     *
     * @throws ComposioRequestException
     */
    public function put(string $url, string $bytes, string $mimetype, bool $azure = false): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new ComposioRequestException('The Composio upload address is not https.');
        }
        $request = $this->requestFactory->createRequest('PUT', $url)
            ->withHeader('Content-Type', $mimetype)
            ->withBody($this->streamFactory->createStream($bytes));
        if ($azure) {
            $request = $request->withHeader('x-ms-blob-type', 'BlockBlob');
        }
        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new ComposioRequestException('The file could not be sent to Composio.', previous: $exception);
        }
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new ComposioRequestException('Composio refused the file (status ' . $response->getStatusCode() . ').');
        }
    }

    /** @param array<string,mixed> $payload */
    private function encode(array $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new ComposioRequestException(
                'The Composio request payload could not be encoded.',
                previous: $exception,
            );
        }
    }

    /** @return array<string,mixed> */
    private function decode(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $body = $this->readBody($response);

        if ($status < 200 || $status >= 300) {
            throw new ComposioRequestException(
                $this->errorMessage($body, $status),
                $status,
                errorSlug: $this->errorDetail($body)[1],
            );
        }

        // A 204 carries no body, and neither does a body of whitespace.
        if (trim($body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ComposioRequestException(
                'Composio returned a response that is not valid JSON.',
                $status,
                $exception,
            );
        }

        // A bare list is a valid JSON document but not a response envelope;
        // wrapping keeps the return type honest for every caller.
        return is_array($decoded)
            ? (array_is_list($decoded) ? ['items' => $decoded] : $decoded)
            : [];
    }

    private function readBody(ResponseInterface $response): string
    {
        $stream = $response->getBody();
        $declaredSize = $stream->getSize();

        if ($declaredSize !== null && $declaredSize > self::MAX_RESPONSE_BYTES) {
            throw new ComposioRequestException(
                'The Composio response is too large to read.',
                $response->getStatusCode(),
            );
        }

        $body = $stream->getContents();

        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new ComposioRequestException(
                'The Composio response is too large to read.',
                $response->getStatusCode(),
            );
        }

        return $body;
    }

    /**
     * Composio's own error text helps whoever reads the log; it must not be
     * trusted or shown as-is, so it is trimmed to a bounded length.
     */
    private function errorMessage(string $body, int $status): string
    {
        [$detail] = $this->errorDetail($body);

        return sprintf(
            'Composio answered %d%s.',
            $status,
            $detail === null ? '' : ': ' . mb_substr($detail, 0, 300),
        );
    }

    /**
     * Composio nests its failures: {"error":{"message":…,"slug":…}}. Reading
     * only the top level, as this did, threw the reason away and left every
     * failure looking identical in the log.
     *
     * The slug matters as much as the message. A 401 can mean this
     * installation's own key is wrong (`APIKey_…`) or that one person's
     * connection lapsed, and telling everyone to reconnect their mailbox
     * because an operator pasted a bad key would be the wrong answer.
     *
     * @return array{0:null|string,1:null|string} message and slug
     */
    private function errorDetail(string $body): array
    {
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            return [null, null];
        }

        $error = $decoded['error'] ?? null;
        $envelope = is_array($error) ? $error : $decoded;

        $message = null;
        foreach (['message', 'detail'] as $key) {
            $value = $envelope[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $message = trim($value);
                break;
            }
        }

        // A rejected payload carries the offending fields in `errors`, and
        // the message alone says only « Validation error while processing
        // request ». Losing that list cost an afternoon: the body named
        // `payload.auth_config_id: Required` and the log did not.
        $errors = $envelope['errors'] ?? null;
        if (is_array($errors) && $errors !== []) {
            $named = array_filter($errors, 'is_string');
            if ($named !== []) {
                $message = trim(($message ?? '') . ' — ' . implode('; ', $named));
            }
        }

        if ($message === null && is_string($error) && trim($error) !== '') {
            $message = trim($error);
        }

        $slug = $envelope['slug'] ?? null;

        return [$message, is_string($slug) && trim($slug) !== '' ? trim($slug) : null];
    }

    /**
     * The configured base URL is honoured only when running tests, and only
     * for a loopback address: an API key must never leave for a host an
     * option row happens to name. Same rule as the web research provider.
     */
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
            throw new ComposioRequestException('Invalid Composio test URL.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (
            !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !in_array($host, ['127.0.0.1', '::1', 'localhost'], true)
        ) {
            throw new ComposioRequestException('Invalid Composio test URL.');
        }

        return $baseUrl;
    }
}
