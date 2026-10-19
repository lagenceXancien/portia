<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Anthropic;

use Generator;
use IteratorAggregate;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use stdClass;

final class StreamResponse implements IteratorAggregate
{
    public function __construct(
        private readonly ResponseInterface $response,
    ) {
    }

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

            yield json_decode($data, flags: JSON_THROW_ON_ERROR);
        }
    }

    /**
     * @return Generator<object>
     */
    private function iterateJson(): Generator
    {
        /** @var object{content?: array<int, object>, usage?: object} $body */
        $body = json_decode(
            $this->response->getBody()->getContents(),
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        $index = 0;

        foreach ($body->content ?? [] as $block) {
            $type = $block->type ?? null;

            if ($type === 'thinking') {
                yield (object) [
                    'type' => 'content_block_start',
                    'index' => $index,
                    'content_block' => (object) ['type' => 'thinking'],
                ];

                $thinking = $block->thinking ?? '';
                if ($thinking !== '') {
                    yield (object) [
                        'type' => 'content_block_delta',
                        'index' => $index,
                        'delta' => (object) [
                            'type' => 'thinking_delta',
                            'thinking' => $thinking,
                        ],
                    ];
                }

                // The signature is what lets the block be sent back on the
                // next tool round; without it the API rejects the turn.
                $signature = $block->signature ?? '';
                if ($signature !== '') {
                    yield (object) [
                        'type' => 'content_block_delta',
                        'index' => $index,
                        'delta' => (object) [
                            'type' => 'signature_delta',
                            'signature' => $signature,
                        ],
                    ];
                }

                $index++;
                continue;
            }

            if ($type === 'redacted_thinking') {
                yield (object) [
                    'type' => 'content_block_start',
                    'index' => $index,
                    'content_block' => $block,
                ];

                $index++;
                continue;
            }

            if ($type === 'text') {
                $text = $block->text ?? '';
                if ($text !== '') {
                    yield (object) [
                        'type' => 'content_block_delta',
                        'index' => $index,
                        'delta' => (object) [
                            'type' => 'text_delta',
                            'text' => $text,
                        ],
                    ];
                }

                $index++;
                continue;
            }

            if ($type === 'tool_use') {
                $toolBlock = clone $block;
                $toolBlock->input = json_encode($block->input ?? new stdClass());

                yield (object) [
                    'type' => 'content_block_start',
                    'index' => $index,
                    'content_block' => $toolBlock,
                ];

                $index++;
            }
        }

        yield (object) [
            'type' => 'message_delta',
            'usage' => $body->usage ?? (object) [],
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
