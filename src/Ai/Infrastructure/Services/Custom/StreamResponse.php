<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Domain\Exceptions\ApiException;
use Generator;
use IteratorAggregate;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class StreamResponse implements IteratorAggregate
{
    public function __construct(
        private readonly ResponseInterface $response,
    ) {}

    /**
     * @inheritDoc
     * @return Generator<object>
     * @throws RuntimeException
     */
    #[Override]
    public function getIterator(): Generator
    {
        if ($this->isJsonResponse()) {
            yield from $this->iterateJson();

            return;
        }

        yield from $this->iterateEventStream();
    }

    private function isJsonResponse(): bool
    {
        $ct = strtolower($this->response->getHeaderLine('Content-Type'));

        if (str_contains($ct, 'text/event-stream')) {
            return false;
        }

        if (str_contains($ct, 'application/json')) {
            return true;
        }

        return false;
    }

    /**
     * @return Generator<object>
     */
    private function iterateEventStream(): Generator
    {
        while (!$this->response->getBody()->eof()) {
            $line = $this->readLine($this->response->getBody());

            if (!str_starts_with($line, 'data:')) {
                continue;
            }

            $data = trim(substr($line, strlen('data:')));

            if ($data === '[DONE]') {
                break;
            }

            /** @var object{error?: object{message: string|array<int, string>, type: string, code: string}} $response */
            $response = json_decode($data, flags: JSON_THROW_ON_ERROR);

            if (isset($response->error)) {
                throw new ApiException(
                    $response->error->metadata->raw
                    ?? $response->error->message
                    ?? $response->error->code
                    ?? 'Unexpected error occurred while communicating with API.'
                );
            }

            yield $response;
        }
    }

    /**
     * @return Generator<object>
     */
    private function iterateJson(): Generator
    {
        /** @var object{choices?: array<int, object>, usage?: object} $body */
        $body = json_decode(
            $this->response->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        $choice = $body->choices[0] ?? null;

        if ($choice) {
            $message = $choice->message ?? null;

            if ($message) {
                if (isset($message->content) && $message->content !== null && $message->content !== '') {
                    $choice->delta = (object) ['content' => $message->content];
                }

                if (isset($message->reasoning_content) && $message->reasoning_content !== '') {
                    $choice->delta = (object) [
                        'reasoning_content' => $message->reasoning_content,
                    ];
                }

                if (isset($message->tool_calls)) {
                    $choice->delta = (object) ['tool_calls' => $message->tool_calls];
                }
            }
        }

        yield $body;
    }

    /**
     * Read a line from the stream.
     */
    private function readLine(StreamInterface $stream): string
    {
        $buffer = '';

        while (!$stream->eof()) {
            if ('' === ($byte = $stream->read(1))) {
                return $buffer;
            }
            $buffer .= $byte;
            if ($byte === "\n") {
                break;
            }
        }

        return $buffer;
    }
}
