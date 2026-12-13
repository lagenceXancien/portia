<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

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
use stdClass;
use Throwable;

class Client
{
    private const BASE_URL = "https://queue.fal.run/";
    private const REST_URL = "https://rest.fal.ai/";
    private const QUEUE_HOST = 'queue.fal.run';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.falai.api_key')]
        private ?string $apiKey = null,
        private ?\Ai\Application\Services\ProviderAlerts $alerts = null,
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
        return $this->sendFixedOriginRequest(
            self::BASE_URL,
            $method,
            $path,
            $body,
            $params,
            $headers,
        );
    }

    public function sendSynchronousRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = [],
    ): ResponseInterface {
        return $this->sendFixedOriginRequest(
            'https://fal.run/',
            $method,
            $path,
            $body,
            $params,
            $headers,
        );
    }

    private function sendFixedOriginRequest(
        string $baseUrl,
        string $method,
        string $path,
        array $body,
        array $params,
        array $headers,
    ): ResponseInterface {
        $response = $this->sendRawFixedOriginRequest(
            $baseUrl,
            $method,
            $path,
            $body,
            $params,
            $headers,
        );
        $code = $response->getStatusCode();

        if ($code === 401) {
            throw new ApiException('The Fal AI API key is incorrect. Contact your workspace owner.');
        }
        if ($code < 200 || $code >= 300) {
            throw $this->responseException(
                $response,
                'Unexpected error occurred while communicating with Fal AI API',
            );
        }
        // ponytail: one small read per accepted request; cache the status if fal traffic ever makes it count.
        if ($method === 'POST') { $this->alerts?->answered('fal'); }

        return $response;
    }

    private function sendRawFixedOriginRequest(
        string $baseUrl,
        string $method,
        string $path,
        array $body,
        array $params,
        array $headers,
    ): ResponseInterface {
        $path = $baseUrl . ltrim($this->assertRelativePath($path), '/');

        $req = $this->requestFactory
            ->createRequest($method, $path)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');

        if ($this->apiKey) {
            $req = $req->withHeader('Authorization', 'Key ' . $this->apiKey);
        }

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

            return $this->client->sendRequest($req);
        }

        if ($body) {
            $stream = $req->getBody();
            $stream->write(json_encode($body));
            $req = $req->withBody($stream);
        }

        return $this->client->sendRequest($req);
    }

    /**
     * Send an authenticated request to a URL returned by the Fal queue API.
     * The URL is converted to a relative path only after exact origin checks.
     */
    public function sendQueueRequest(
        string $method,
        string $url,
        array $body = [],
        array $params = [],
        array $headers = [],
    ): ResponseInterface {
        return $this->sendRequest(
            $method,
            $this->queuePath($url),
            $body,
            $params,
            $headers,
        );
    }

    public function readQueueResult(string $url): ?stdClass
    {
        try {
            $response = $this->sendRawFixedOriginRequest(
                self::BASE_URL,
                'GET',
                $this->queuePath($url),
                [],
                [],
                [],
            );
        } catch (Throwable) {
            return null;
        }

        if (
            $response->getStatusCode() < 200
            || $response->getStatusCode() >= 300
        ) {
            $error = $this->responseDetails(
                $response,
                'Generation failed at the provider.',
            );
            if ($error['retryable']) {
                return null;
            }

            return (object) [
                'status' => 'ERROR',
                'error' => $error['message'],
                'error_type' => $error['error_type'],
            ];
        }

        try {
            $payload = json_decode((new ProviderResponseReader())->read(
                $response,
                ProviderResponseReader::MAX_RESULT_JSON_BYTES,
            ));
            $billableUnits = trim(
                $response->getHeaderLine('x-fal-billable-units')
            );

            return (object) [
                'status' => 'OK',
                'payload' => $payload instanceof stdClass
                    ? $payload
                    : new stdClass(),
                'billable_units' => is_numeric($billableUnits)
                    ? (float) $billableUnits
                    : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    public function queuePath(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Invalid Fal queue URL.');
        }

        if (
            strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== self::QUEUE_HOST
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException('Fal queue URL origin is not allowed.');
        }

        $path = (string) ($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        return $this->assertRelativePath($path);
    }

    public function uploadFileToCdn(
        string $contents,
        string $filename,
        string $contentType
    ): string {
        if (!$this->apiKey) {
            throw new ApiException('The Fal AI API key is incorrect. Contact your workspace owner.');
        }

        $initReq = $this->requestFactory
            ->createRequest(
                'POST',
                self::REST_URL . 'storage/upload/initiate?storage_type=fal-cdn-v3'
            )
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Key ' . $this->apiKey);

        $stream = $initReq->getBody();
        $stream->write(json_encode([
            'content_type' => $contentType,
            'file_name' => $filename,
        ]));
        $initReq = $initReq->withBody($stream);

        $initResp = $this->client->sendRequest($initReq);
        $this->throwIfFailed($initResp, 'Unable to prepare Fal AI file upload.');

        $initBody = json_decode(ProviderResponseReader::read($initResp), true);
        $uploadUrl = is_array($initBody) ? trim((string) ($initBody['upload_url'] ?? '')) : '';
        $fileUrl = is_array($initBody) ? trim((string) ($initBody['file_url'] ?? '')) : '';

        if ($uploadUrl === '' || $fileUrl === '') {
            throw new ApiException('Fal AI did not return a usable upload URL.');
        }

        $this->assertUploadUrl($uploadUrl);
        $this->assertFalMediaUrl($fileUrl);

        $uploadReq = $this->requestFactory
            ->createRequest('PUT', $uploadUrl)
            ->withHeader('Content-Type', $contentType)
            ->withBody($this->streamFactory->createStream($contents));

        $uploadResp = $this->client->sendRequest($uploadReq);
        $this->throwIfFailed($uploadResp, 'Unable to upload the voice sample to Fal AI.');

        return $fileUrl;
    }

    private function throwIfFailed(
        ResponseInterface $resp,
        string $fallbackMessage
    ): void {
        $code = $resp->getStatusCode();
        if ($code >= 200 && $code < 300) {
            return;
        }

        throw $this->responseException($resp, $fallbackMessage);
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

    private function assertUploadUrl(string $url): void
    {
        $host = $this->assertHttpsUrl($url);
        if (
            $host !== 'storage.googleapis.com'
            && $host !== 'fal.media'
            && !str_ends_with($host, '.fal.media')
        ) {
            throw new ApiException('Fal AI returned an untrusted upload URL.');
        }
    }

    private function assertFalMediaUrl(string $url): void
    {
        $host = $this->assertHttpsUrl($url);
        if ($host !== 'fal.media' && !str_ends_with($host, '.fal.media')) {
            throw new ApiException('Fal AI returned an untrusted file URL.');
        }
    }

    private function assertHttpsUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
        ) {
            throw new ApiException('Fal AI returned an invalid secure URL.');
        }

        return strtolower(rtrim((string) $parts['host'], '.'));
    }

    public function normalizeProviderError(mixed $error, string $fallbackMessage): string
    {
        return $this->normalizeErrorMessage($error, $fallbackMessage);
    }

    private function responseException(
        ResponseInterface $response,
        string $fallbackMessage,
    ): ApiException {
        $error = $this->responseDetails($response, $fallbackMessage);
        // « User is locked. Reason: Exhausted balance » (403, 28/09): the admins are told, the person is not.
        if (stripos($error['message'], 'exhausted balance') !== false) {
            $this->alerts?->exhausted('fal', $error['message']);
            return new \Ai\Domain\Exceptions\ProviderQuotaExhaustedException();
        }

        return new ApiException($error['message']);
    }

    /**
     * @return array{message:string,retryable:bool,error_type:?string}
     */
    private function responseDetails(
        ResponseInterface $response,
        string $fallbackMessage,
    ): array {
        $contents = (new ProviderResponseReader())->read(
            $response,
            allowEmpty: true,
        );
        $body = json_decode($contents);
        $error = $body instanceof stdClass
            ? ($body->detail ?? $body->status ?? $body->message ?? $body->error ?? null)
            : ($contents ?: $fallbackMessage);

        return [
            'message' => $this->normalizeErrorMessage($error, $fallbackMessage),
            'retryable' => $this->isRetryableResponse($response),
            'error_type' => $this->extractErrorType($body),
        ];
    }

    private function isRetryableResponse(ResponseInterface $response): bool
    {
        $header = strtolower(trim($response->getHeaderLine('X-Fal-Retryable')));
        if (in_array($header, ['1', 'true', 'yes'], true)) {
            return true;
        }
        if (in_array($header, ['0', 'false', 'no'], true)) {
            return false;
        }

        $status = $response->getStatusCode();

        // The queue status endpoint can report COMPLETED while the result
        // endpoint is still being published, hence the retryable 404. A bare
        // 500 result, however, is how Fal exposes a terminal model execution
        // failure (and its dashboard records it as such). Retrying that result
        // forever leaves the library item queued and its credits reserved.
        // Gateway/service failures remain retryable, as does any response
        // explicitly marked retryable by Fal above.
        return ($status >= 502 && $status <= 599)
            || in_array($status, [404, 408, 409, 425, 429], true);
    }

    private function extractErrorType(mixed $body): ?string
    {
        if (!$body instanceof stdClass) {
            return null;
        }

        $type = trim((string) ($body->error_type ?? ''));
        if ($type !== '') {
            return $type;
        }

        $detail = $body->detail ?? null;
        if (is_array($detail)) {
            foreach ($detail as $item) {
                if (!$item instanceof stdClass) {
                    continue;
                }

                $type = trim((string) ($item->type ?? ''));
                if ($type !== '') {
                    return $type;
                }
            }
        }

        return null;
    }

    private function normalizeErrorMessage(mixed $error, string $fallbackMessage): string
    {
        if (is_array($error)) {
            $messages = [];
            foreach ($error as $item) {
                $message = $this->normalizeErrorMessage($item, '');
                if ($message !== '') {
                    $messages[] = $message;
                }
            }

            return $messages ? implode("\n", array_unique($messages)) : $fallbackMessage;
        }

        if ($error instanceof stdClass) {
            $type = strtolower(trim((string) ($error->type ?? '')));
            $message = trim((string) ($error->msg ?? $error->message ?? $error->error ?? ''));

            if (
                $type === 'content_policy_violation'
                || (
                    str_contains(strtolower($message), 'content')
                    && str_contains(strtolower($message), 'checker')
                )
            ) {
                $suggestion = trim((string) ($error->extra_info->prompt_suggestion ?? ''));
                $friendly = 'This request was blocked by the model’s safety check. '
                    . 'Make sure your text and media follow the provider’s rules, '
                    . 'then try again with a different description or media.';

                if ($suggestion !== '') {
                    $friendly .= ' Suggestion: ' . $suggestion;
                }

                return $friendly;
            }

            if ($message !== '') {
                // « Field required » sans le champ n'apprend rien : fal le donne dans loc (30/09, Kling O1 Image sans image_urls).
                $field = is_array($error->loc ?? null) ? end($error->loc) : null;
                return is_string($field) && $field !== 'body' ? $message . ': ' . $field : $message;
            }

            if (isset($error->error)) {
                return $this->normalizeErrorMessage($error->error, $fallbackMessage);
            }

            if (isset($error->detail)) {
                return $this->normalizeErrorMessage($error->detail, $fallbackMessage);
            }

            return json_encode($error) ?: $fallbackMessage;
        }

        if (is_scalar($error)) {
            $message = trim((string) $error);
            return $message !== '' ? $message : $fallbackMessage;
        }

        return json_encode($error) ?: $fallbackMessage;
    }
}
