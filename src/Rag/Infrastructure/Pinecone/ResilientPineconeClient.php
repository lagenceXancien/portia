<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Shared\Domain\ValueObjects\Id;

final readonly class ResilientPineconeClient
{
    public function __construct(
        private PineconeTransportInterface $transport,
        private RagProviderCredentialProviderInterface $credentials,
        private PineconeCircuitBreakerInterface $circuit,
        private PineconeDelayInterface $delay,
        private PineconeJitterInterface $jitter,
        private int $maxAttempts = 4,
        private int $maximumDelayMilliseconds = 30000,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 8 || $maximumDelayMilliseconds < 0) {
            throw new \InvalidArgumentException('Pinecone retry configuration is out of bounds.');
        }
    }

    public function send(Id $workspaceId, PineconeTransportRequest $request): PineconeTransportResponse
    {
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            $this->circuit->assertClosed($workspaceId);
            try {
                $response = $this->transport->send($this->authenticated($request));
            } catch (PineconeTransportException $error) {
                $this->circuit->recordFailure($workspaceId, 'PINECONE_TIMEOUT');
                if ($attempt < $this->maxAttempts && $this->isRetrySafe($request)) {
                    $this->wait($attempt, null);
                    continue;
                }
                if ($error->requestMayHaveBeenAccepted && !$request->retrySafe) {
                    throw new PineconeUnknownOutcomeException($error);
                }
                throw new PineconeClientException('PINECONE_TIMEOUT', previous: $error);
            }

            if ($response->status >= 200 && $response->status < 300) {
                $this->circuit->recordSuccess($workspaceId);
                return $response;
            }
            $safeCode = $this->safeCode($response->status, $response->body);
            // A monthly quota is not a burst: retrying only spends the wait.
            if ($this->transient($response->status) && $safeCode !== 'PINECONE_QUOTA_REACHED') {
                $this->circuit->recordFailure($workspaceId, $safeCode);
                if ($attempt < $this->maxAttempts && $this->isRetrySafe($request)) {
                    $this->wait($attempt, $response->headers['retry-after'] ?? null);
                    continue;
                }
            }
            // A 400/403 on a file upload is that document's failure (content,
            // size, quota): on 30/09 one such 403 cut search and sync for the
            // whole workspace for 38 h. Only a rejected key or a refusal on a
            // workspace-wide call still degrades the connection.
            $documentLevel = $request->multipartFile !== null && in_array($response->status, [400, 403], true);
            if ((!$documentLevel && in_array($response->status, [400, 401, 403], true)) || $safeCode === 'PINECONE_QUOTA_REACHED') {
                $this->circuit->recordFailure($workspaceId, $safeCode);
            }
            throw new PineconeClientException(
                $safeCode,
                $response->status,
                isset($response->headers['retry-after'])
                    ? $this->retryAfterMilliseconds($response->headers['retry-after'])
                    : null,
            );
        }

        throw new PineconeClientException('PINECONE_UNAVAILABLE');
    }

    private function authenticated(PineconeTransportRequest $request): PineconeTransportRequest
    {
        return new PineconeTransportRequest(
            $request->method,
            $request->url,
            $request->headers + [
                'Api-Key' => $this->credentials->apiKey(),
                'X-Pinecone-Api-Version' => '2026-04',
                'Accept' => 'application/json',
            ],
            $request->jsonBody,
            $request->multipartFile,
            $request->connectTimeoutSeconds,
            $request->responseTimeoutSeconds,
            $request->retrySafe,
        );
    }

    private function wait(int $attempt, ?string $retryAfter): void
    {
        $milliseconds = $retryAfter === null
            ? 250 * (2 ** ($attempt - 1)) + $this->jitter->milliseconds(200)
            : $this->retryAfterMilliseconds($retryAfter);
        $this->delay->waitMilliseconds(min($milliseconds, $this->maximumDelayMilliseconds));
    }

    private function retryAfterMilliseconds(string $value): int
    {
        if (ctype_digit(trim($value))) {
            return max(0, (int) trim($value) * 1000);
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? 0 : max(0, ($timestamp - time()) * 1000);
    }

    private function transient(int $status): bool
    {
        return $status === 429 || in_array($status, [500, 502, 503, 504], true);
    }

    private function isRetrySafe(PineconeTransportRequest $request): bool
    {
        return $request->retrySafe
            || in_array($request->method, ['GET', 'HEAD', 'PUT', 'DELETE'], true);
    }

    private function safeCode(int $status, string $body = ''): string
    {
        if ($status === 400) {
            return $this->safeBadRequestCode($body);
        }
        // Pinecone answers 429 both to a burst and to the plan's monthly
        // context-token limit (02/10: 500 000 tokens, reached in two days).
        $message = strtolower($body);
        if ($status === 429 && (str_contains($message, 'limit') && str_contains($message, 'month') || str_contains($message, 'upgrade'))) {
            return 'PINECONE_QUOTA_REACHED';
        }

        return match ($status) {
            401 => 'PINECONE_CREDENTIAL_INVALID',
            403 => 'PINECONE_PERMISSION_DENIED',
            404 => 'PINECONE_NOT_FOUND',
            409 => 'PINECONE_CONFLICT',
            413 => 'PINECONE_FILE_TOO_LARGE',
            415, 422 => 'PINECONE_FILE_UNSUPPORTED',
            429 => 'PINECONE_THROTTLED',
            500, 502, 503, 504 => 'PINECONE_UNAVAILABLE',
            default => 'PINECONE_REQUEST_FAILED',
        };
    }

    private function safeBadRequestCode(string $body): string
    {
        // The provider body is never logged or returned. We only use a small
        // allowlist of protocol terms to turn a 400 into an actionable, safe
        // application code.
        $message = strtolower($body);

        if (str_contains($message, 'assistant not ready')) {
            return 'PINECONE_ASSISTANT_NOT_READY';
        }
        if (str_contains($message, 'region')) {
            return 'PINECONE_REGION_UNAVAILABLE';
        }
        if (
            str_contains($message, 'plan')
            || str_contains($message, 'subscription')
            || str_contains($message, 'billing')
        ) {
            return 'PINECONE_PLAN_REQUIRED';
        }
        if (str_contains($message, 'limit') || str_contains($message, 'quota')) {
            return 'PINECONE_QUOTA_REACHED';
        }
        if (str_contains($message, 'version')) {
            return 'PINECONE_API_VERSION_UNSUPPORTED';
        }
        if (str_contains($message, 'instruction')) {
            return 'PINECONE_ASSISTANT_CONFIGURATION_INVALID';
        }

        return 'PINECONE_REQUEST_INVALID';
    }
}
