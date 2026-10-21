<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

/** Authenticates, bounds, and byte-validates one xAI upload request. */
final class WebhookRequestValidator
{
    private const MAX_BODY_BYTES = 1_048_576;
    private const TIMESTAMP_MAX_AGE = 1800;
    private const TIMESTAMP_MAX_FUTURE = 300;

    private bool $enabled;
    private ProviderMediaInspector $mediaInspector;

    public function __construct(
        private ?string $secret,
        mixed $enabled,
        private ?LoggerInterface $logger = null,
    ) {
        // Configuration is an external boundary: only a native true enables it.
        $this->enabled = $enabled === true;
        $this->mediaInspector = new ProviderMediaInspector();
    }

    public function validate(ServerRequestInterface $request): WebhookUpload
    {
        $this->assertAvailable($request);
        [$itemId, $signature, $timestampText] =
            $this->signatureParameters($request);
        $this->assertTimestamp($request, $timestampText);
        $this->assertSignature(
            $request,
            $itemId,
            $timestampText,
            $signature,
        );
        $contentType = $this->contentType($request);
        $videoContent = $this->readBody($request);
        $this->assertVideo($request, $videoContent, $contentType);

        return new WebhookUpload(
            $itemId,
            $videoContent,
            hash('sha256', $itemId . '|' . $timestampText . '|' . $signature),
        );
    }

    private function assertAvailable(ServerRequestInterface $request): void
    {
        if (!$this->enabled) {
            $this->logRejection($request, 'feature_disabled');
            throw new HttpException(
                'Provider webhooks are temporarily disabled.',
                StatusCode::SERVICE_UNAVAILABLE,
            );
        }

        if (empty($this->secret)) {
            $this->logRejection($request, 'secret_missing');
            throw new HttpException(
                'Webhook not configured',
                StatusCode::SERVICE_UNAVAILABLE,
            );
        }
    }

    /** @return array{string,string,string} */
    private function signatureParameters(
        ServerRequestInterface $request
    ): array {
        $itemId = (string) $request->getAttribute('id');
        $params = $request->getQueryParams();
        $signature = $params['sig'] ?? null;
        $timestampText = $params['t'] ?? null;

        if (
            !is_string($signature)
            || !is_string($timestampText)
            || $signature === ''
            || $timestampText === ''
            || strlen($timestampText) > 12
            || !ctype_digit($timestampText)
        ) {
            $this->logRejection($request, 'signature_parameters');
            throw new HttpException(
                'Missing signature parameters',
                StatusCode::BAD_REQUEST
            );
        }

        return [$itemId, $signature, $timestampText];
    }

    private function assertTimestamp(
        ServerRequestInterface $request,
        string $timestampText,
    ): void {
        $timestamp = (int) $timestampText;
        $now = time();
        if (
            $timestamp < $now - self::TIMESTAMP_MAX_AGE
            || $timestamp > $now + self::TIMESTAMP_MAX_FUTURE
        ) {
            $this->logRejection($request, 'signature_expired');
            throw new HttpException(
                'Signature expired',
                StatusCode::BAD_REQUEST
            );
        }
    }

    private function assertSignature(
        ServerRequestInterface $request,
        string $itemId,
        string $timestampText,
        string $signature,
    ): void {
        $payload = $itemId . '|' . $timestampText;
        $expected = hash_hmac('sha256', $payload, (string) $this->secret, true);
        $provided = base64_decode($signature, true);

        if (
            !is_string($provided)
            || strlen($provided) !== strlen($expected)
            || !hash_equals($expected, $provided)
        ) {
            $this->logRejection($request, 'signature');
            throw new HttpException(
                'Invalid signature',
                StatusCode::BAD_REQUEST
            );
        }
    }

    private function contentType(ServerRequestInterface $request): string
    {
        $contentType = strtolower(trim(strtok(
            $request->getHeaderLine('Content-Type'),
            ';',
        ) ?: ''));
        if ($contentType !== 'video/mp4') {
            $this->logRejection($request, 'content_type');
            throw new HttpException(
                'Invalid video content type.',
                StatusCode::BAD_REQUEST,
            );
        }

        return $contentType;
    }

    private function readBody(ServerRequestInterface $request): string
    {
        $this->assertContentLength($request);
        $stream = $request->getBody();
        $contents = $this->readStream($request, $stream);
        $this->assertCompleteBody($request, $contents, $stream);

        return $contents;
    }

    private function assertContentLength(ServerRequestInterface $request): void
    {
        $contentLength = trim($request->getHeaderLine('Content-Length'));
        if ($contentLength !== '' && !ctype_digit($contentLength)) {
            $this->logRejection($request, 'content_length');
            throw new HttpException('Invalid request', StatusCode::BAD_REQUEST);
        }

        if (
            $contentLength !== ''
            && (int) $contentLength > self::MAX_BODY_BYTES
        ) {
            $this->logRejection($request, 'body_size');
            throw new HttpException(
                'Webhook payload is too large.',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }
    }

    private function readStream(
        ServerRequestInterface $request,
        StreamInterface $stream,
    ): string {
        $contents = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_BODY_BYTES + 1 - strlen($contents);
            if ($remaining < 1) {
                break;
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                // php://input only reports EOF after an empty read: the read
                // above can reach the end the loop condition had not seen yet.
                // @phpstan-ignore if.alwaysFalse
                if ($stream->eof()) {
                    break;
                }
                $this->logRejection($request, 'body_read');
                throw new HttpException(
                    'Invalid request',
                    StatusCode::BAD_REQUEST,
                );
            }
            $contents .= $chunk;
        }

        return $contents;
    }

    private function assertCompleteBody(
        ServerRequestInterface $request,
        string $contents,
        StreamInterface $stream,
    ): void {
        if ($contents === '') {
            $this->logRejection($request, 'empty_body');
            throw new HttpException(
                'Empty video content.',
                StatusCode::BAD_REQUEST,
            );
        }

        if (strlen($contents) > self::MAX_BODY_BYTES || !$stream->eof()) {
            $this->logRejection($request, 'body_size');
            throw new HttpException(
                'Webhook payload is too large.',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }
    }

    private function assertVideo(
        ServerRequestInterface $request,
        string $contents,
        string $contentType,
    ): void {
        try {
            $media = $this->mediaInspector->inspectVideo(
                $contents,
                $contentType,
            );
            if ($media->contentType !== 'video/mp4') {
                throw new ApiException('xAI upload must be an MP4 video.');
            }
        } catch (ApiException) {
            $this->logRejection($request, 'video_bytes');
            throw new HttpException(
                'Invalid video content.',
                StatusCode::BAD_REQUEST,
            );
        }
    }

    private function logRejection(
        ServerRequestInterface $request,
        string $reason,
    ): void {
        $this->logger?->warning('xAI webhook rejected', [
            'provider' => 'xai',
            'reason' => $reason,
            'item_digest' => hash(
                'sha256',
                (string) $request->getAttribute('id'),
            ),
        ]);
    }
}
