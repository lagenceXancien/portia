<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use Easy\Emitter\Traits\SapiEmitterTrait;
use Easy\Http\ResponseEmitter\EmitterInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Emits a response like Easy\Emitter\SapiEmitter, but writes the body piece
 * by piece instead of turning it into one string first.
 *
 * SapiEmitter echoes the body as a string: a file download held the whole
 * file in PHP memory (a 300 MB video took 300 MB), and a video larger than
 * memory_limit could not be downloaded. Read in chunks, the memory stays the
 * size of one chunk whatever the size of the file.
 *
 * The bytes sent are the same as SapiEmitter's: a seekable body is sent from
 * its start, a body that cannot be read sends what its string cast gives.
 */
final class ChunkedSapiEmitter implements EmitterInterface
{
    use SapiEmitterTrait;

    public const CHUNK_SIZE = 65536;

    public function emit(ResponseInterface $response): void
    {
        $this->assertNoPreviousOutput();
        $this->emitStatusLine($response);
        $this->emitHeaders($response);
        $this->emitBody($response);
    }

    private function emitBody(ResponseInterface $response): void
    {
        $body = $response->getBody();

        if (!$body->isReadable()) {
            echo $body;
            return;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        while (!$body->eof()) {
            echo $body->read(self::CHUNK_SIZE);
        }
    }
}
