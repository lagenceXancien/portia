<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphCircuitBreakerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphResponse;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphUnknownOutcomeException;

final class ResilientGraphClient implements GraphClientInterface
{
    public function __construct(
        private GraphTransportInterface $transport,
        private GraphAccessTokenProviderInterface $tokens,
        private GraphCapabilityGateInterface $capabilities,
        private GraphCircuitBreakerInterface $circuitBreaker,
        private GraphDelayInterface $delay,
        private GraphJitterInterface $jitter,
        private GraphUrlPolicy $urlPolicy,
        private int $maxAttempts = 2,
        private int $maxRetryDelayMilliseconds = 30000,
        private float $connectTimeoutSeconds = 5.0,
        private float $responseTimeoutSeconds = 10.0,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 8 || $maxRetryDelayMilliseconds < 0) {
            throw new \InvalidArgumentException('Graph retry configuration is out of bounds.');
        }
    }

    public function request(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
    ): GraphResponse {
        $url = $this->urlPolicy->resolve($request->pathOrNextLink);
        $correlationId = bin2hex(random_bytes(16));

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            $this->capabilities->assertAllowed($context, $capability);
            $this->circuitBreaker->assertClosed($context);
            try {
                $lease = $this->tokens->tokenFor($context);
            } catch (GraphClientException $error) {
                // No Graph request has been sent yet, even for a write.
                // Retry only temporary token-service failures; consent and
                // revoked credentials must still fail immediately.
                if ($error->publicCode !== 'TOKEN_ENDPOINT_UNAVAILABLE' || $attempt === $this->maxAttempts) {
                    throw $error;
                }
                $this->waitBeforeRetry($attempt, null);
                continue;
            }
            try {
                $response = $lease->use(function (string $token) use (
                    $request,
                    $url,
                    $correlationId,
                ): GraphTransportResponse {
                    $headers = $request->headers + [
                        'Accept' => 'application/json',
                        'Authorization' => 'Bearer ' . $token,
                        'client-request-id' => $correlationId,
                        'return-client-request-id' => 'true',
                    ];
                    if ($request->idempotencyKey !== null) {
                        $headers['Idempotency-Key'] = $request->idempotencyKey;
                    }

                    return $this->transport->send(new GraphTransportRequest(
                        $request->method,
                        $url,
                        $headers,
                        $request->body,
                        $this->connectTimeoutSeconds,
                        $this->responseTimeoutSeconds,
                    ));
                });
            } catch (GraphTransportException $error) {
                $this->circuitBreaker->recordFailure($context);
                if (!$request->isSafeOrIdempotent() && $error->requestMayHaveBeenAccepted) {
                    throw new GraphUnknownOutcomeException();
                }
                if (!$request->isSafeOrIdempotent() || $attempt === $this->maxAttempts) {
                    throw new GraphClientException('GRAPH_TIMEOUT', 'Microsoft Graph did not respond in time.', previous: $error);
                }
                $this->waitBeforeRetry($attempt, null);
                continue;
            }

            if ($response->status >= 200 && $response->status < 300) {
                $this->circuitBreaker->recordSuccess($context);
                return new GraphResponse(
                    $response->status,
                    $this->safeResponseHeaders($response->headers),
                    $response->body,
                    $correlationId,
                );
            }

            if ($this->isTransient($response->status)) {
                $this->circuitBreaker->recordFailure($context);
                if ($request->isSafeOrIdempotent() && $attempt < $this->maxAttempts) {
                    $this->waitBeforeRetry($attempt, $response->headers['retry-after'] ?? null);
                    continue;
                }
            }

            throw $this->normalizedError($response->status);
        }

        throw new GraphClientException('GRAPH_UNAVAILABLE', 'Microsoft Graph is unavailable.');
    }

    public function paginate(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
        int $maxPages = 20,
        int $maxItems = 1000,
    ): array {
        if ($request->method !== 'GET' || $maxPages < 1 || $maxPages > 100 || $maxItems < 1 || $maxItems > 10000) {
            throw new GraphClientException('GRAPH_PAGINATION_INVALID', 'Invalid Microsoft Graph pagination request.');
        }
        $items = [];
        $seen = [];
        $next = $request->pathOrNextLink;
        for ($page = 1; $page <= $maxPages; $page++) {
            $url = $this->urlPolicy->resolve($next);
            if (isset($seen[$url])) {
                throw new GraphClientException('GRAPH_PAGINATION_LOOP', 'Microsoft Graph pagination loop detected.');
            }
            $seen[$url] = true;
            $payload = $this->request(
                $context,
                $capability,
                new GraphRequest('GET', $url, headers: $request->headers),
            )->json();
            $values = $payload['value'] ?? null;
            if (!is_array($values)) {
                throw new GraphClientException('GRAPH_RESPONSE_INVALID', 'Microsoft Graph returned an invalid collection.');
            }
            foreach ($values as $value) {
                if (!is_array($value)) {
                    throw new GraphClientException('GRAPH_RESPONSE_INVALID', 'Microsoft Graph returned an invalid collection item.');
                }
                $items[] = $value;
                if (count($items) > $maxItems) {
                    throw new GraphClientException('GRAPH_PAGINATION_LIMIT', 'Microsoft Graph item limit was reached.');
                }
            }
            $nextLink = $payload['@odata.nextLink'] ?? null;
            if ($nextLink === null) {
                return $items;
            }
            if (!is_string($nextLink)) {
                throw new GraphClientException('GRAPH_RESPONSE_INVALID', 'Microsoft Graph returned an invalid next link.');
            }
            $next = $nextLink;
        }

        throw new GraphClientException('GRAPH_PAGINATION_LIMIT', 'Microsoft Graph page limit was reached.');
    }

    private function waitBeforeRetry(int $attempt, ?string $retryAfter): void
    {
        $milliseconds = $retryAfter === null
            ? (250 * (2 ** ($attempt - 1))) + $this->jitter->milliseconds(200)
            : $this->retryAfterMilliseconds($retryAfter);
        $this->delay->waitMilliseconds(min($this->maxRetryDelayMilliseconds, $milliseconds));
    }

    private function retryAfterMilliseconds(string $value): int
    {
        if (ctype_digit(trim($value))) {
            return max(0, (int) trim($value) * 1000);
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? 0 : max(0, ($timestamp - time()) * 1000);
    }

    private function isTransient(int $status): bool
    {
        return $status === 429 || in_array($status, [500, 502, 503, 504], true);
    }

    private function normalizedError(int $status): GraphClientException
    {
        return match ($status) {
            401 => new GraphClientException('GRAPH_AUTH_REQUIRED', 'Microsoft authorization must be renewed.', $status),
            403 => new GraphClientException('GRAPH_PERMISSION_DENIED', 'Microsoft permission is missing or insufficient.', $status),
            404 => new GraphClientException('GRAPH_NOT_FOUND', 'The Microsoft resource is unavailable.', $status),
            409, 412 => new GraphClientException('GRAPH_CONFLICT', 'The Microsoft resource changed concurrently.', $status),
            429 => new GraphClientException('GRAPH_THROTTLED', 'Microsoft Graph throttled the request.', $status),
            500, 502, 503, 504 => new GraphClientException('GRAPH_UNAVAILABLE', 'Microsoft Graph is unavailable.', $status),
            default => new GraphClientException('GRAPH_REQUEST_FAILED', 'Microsoft Graph rejected the request.', $status),
        };
    }

    /** @param array<string, string> $headers @return array<string, string> */
    private function safeResponseHeaders(array $headers): array
    {
        return array_intersect_key($headers, array_flip([
            'request-id',
            'client-request-id',
            'retry-after',
            'etag',
            'content-type',
        ]));
    }
}
