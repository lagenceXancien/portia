<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Cohere;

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

            /** @var object{message: string} $response */
            $response = json_decode($data, flags: JSON_THROW_ON_ERROR);

            if (isset($response->message)) {
                throw new ApiException($response->message);
            }

            yield $response;
        }
    }

    /**
     * @return Generator<object>
     */
    private function iterateJson(): Generator
    {
        /** @var object{message?: object, usage?: object} $body */
        $body = json_decode(
            $this->response->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        $message = $body->message ?? null;

        if ($message) {
            $content = $message->content ?? null;

            if (is_object($content)) {
                if (isset($content->thinking) && $content->thinking !== '') {
                    yield (object) [
                        'type' => 'content-delta',
                        'delta' => (object) [
                            'message' => (object) [
                                'content' => (object) ['thinking' => $content->thinking],
                            ],
                        ],
                    ];
                }

                if (isset($content->text) && $content->text !== '') {
                    yield (object) [
                        'type' => 'content-delta',
                        'delta' => (object) [
                            'message' => (object) [
                                'content' => (object) ['text' => $content->text],
                            ],
                        ],
                    ];
                }
            } elseif (is_string($content) && $content !== '') {
                yield (object) [
                    'type' => 'content-delta',
                    'delta' => (object) [
                        'message' => (object) [
                            'content' => (object) ['text' => $content],
                        ],
                    ],
                ];
            }

            if (isset($message->tool_calls)) {
                foreach (array_values((array) $message->tool_calls) as $i => $call) {
                    yield (object) [
                        'type' => 'tool-call-start',
                        'index' => $i,
                        'delta' => (object) [
                            'message' => (object) ['tool_calls' => $call],
                        ],
                    ];
                }
            }
        }

        yield (object) [
            'type' => 'message-end',
            'delta' => (object) [
                'usage' => (object) [
                    'billed_units' => (object) [
                        'input_tokens' => $body->usage->billed_units->input_tokens ?? $body->usage->tokens->input_tokens ?? 0,
                        'output_tokens' => $body->usage->billed_units->output_tokens ?? $body->usage->tokens->output_tokens ?? 0,
                    ],
                ],
            ],
        ];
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
