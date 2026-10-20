<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/** Reads the signed request body without allowing unbounded buffering. */
final class OpenAiWebhookBodyReader
{
    private const MAX_BODY_BYTES = 1024 * 1024;

    public function __construct(
        private OpenAiWebhookRejectionLogger $rejections,
    ) {
    }

    public function read(ServerRequestInterface $request): string
    {
        $this->assertContentLength($request);
        $stream = $request->getBody();
        $contents = $this->readStream($stream, $request);
        $this->assertCompleteBody($contents, $stream, $request);

        return $contents;
    }

    private function assertContentLength(ServerRequestInterface $request): void
    {
        $length = trim($request->getHeaderLine('Content-Length'));
        if ($length === '') {
            return;
        }
        if (!ctype_digit($length)) {
            $this->reject($request, 'content_length', StatusCode::BAD_REQUEST);
        }
        if ((int) $length > self::MAX_BODY_BYTES) {
            $this->rejectTooLarge($request);
        }
    }

    private function readStream(
        StreamInterface $stream,
        ServerRequestInterface $request,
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
                $this->reject($request, 'body_read', StatusCode::BAD_REQUEST);
            }
            $contents .= $chunk;
        }

        return $contents;
    }

    private function assertCompleteBody(
        string $contents,
        StreamInterface $stream,
        ServerRequestInterface $request,
    ): void {
        if (strlen($contents) > self::MAX_BODY_BYTES) {
            $this->rejectTooLarge($request);
        }
        if (!$stream->eof()) {
            $this->rejectTooLarge($request);
        }
    }

    private function rejectTooLarge(ServerRequestInterface $request): never
    {
        $this->rejections->request($request, 'body_size');
        throw new HttpException(
            'Webhook payload is too large.',
            StatusCode::PAYLOAD_TOO_LARGE,
        );
    }

    private function reject(
        ServerRequestInterface $request,
        string $reason,
        StatusCode $status,
    ): never {
        $this->rejections->request($request, $reason);
        throw new HttpException('Invalid request', $status);
    }
}
