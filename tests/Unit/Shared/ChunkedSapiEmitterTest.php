<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Application;
use Easy\Container\Container;
use Easy\Emitter\SapiEmitter;
use Easy\Http\ResponseEmitter\EmitterInterface;
use Easy\Http\ResponseEmitter\Exceptions\PreviousOutputExceptionInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Http\ChunkedSapiEmitter;
use Shared\Infrastructure\Providers\HttpServiceProvider;

/**
 * A download is written piece by piece: PHP memory stays the size of a chunk
 * whatever the size of the file, and every response sends the same bytes as
 * before.
 *
 * Each test runs in its own process: emitting sends headers, and a process
 * that has printed anything can no longer send them.
 */
final class ChunkedSapiEmitterTest extends TestCase
{
    /** Several hundred MB, not a multiple of the chunk size. */
    private const LARGE_SIZE = 300 * 1048576 + 12345;

    /** "A few MB", as the ticket says; a whole file is hundreds. */
    private const MEMORY_BUDGET = 4 * 1048576;

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testALargeDownloadIsSentWholeWithBoundedMemory(): void
    {
        ini_set('memory_limit', '1G');
        $path = $this->largeFile();
        $expected = hash_file('sha256', $path);

        $response = new PrivateFileResponse(fopen($path, 'rb'), 'Mon-Espace_Chien_2026-11-11.mp4', false);

        // The name, the type and the length go with the file.
        self::assertSame(
            'attachment; filename="Mon-Espace_Chien_2026-11-11.mp4"; '
            . "filename*=UTF-8''Mon-Espace_Chien_2026-11-11.mp4",
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame((string) self::LARGE_SIZE, $response->getHeaderLine('Content-Length'));

        $hash = hash_init('sha256');
        $sent = 0;
        $largest = 0;
        ob_start(static function (string $buffer) use ($hash, &$sent, &$largest): string {
            hash_update($hash, $buffer);
            $sent += strlen($buffer);
            $largest = max($largest, strlen($buffer));

            return '';
        }, 8192);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        (new ChunkedSapiEmitter())->emit($response);
        $peak = memory_get_peak_usage() - $before;
        ob_end_flush();

        self::assertSame(self::LARGE_SIZE, $sent);
        self::assertSame($expected, hash_final($hash), 'The bytes sent are the bytes of the file.');
        self::assertLessThan(self::MEMORY_BUDGET, $peak, sprintf('Emitting used %.1f MB.', $peak / 1048576));
        self::assertLessThanOrEqual(ChunkedSapiEmitter::CHUNK_SIZE, $largest, 'The body is written chunk by chunk.');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheApplicationEmitsWithTheChunkedEmitter(): void
    {
        $container = new Container();
        (new HttpServiceProvider())->register(new Application($container));

        self::assertInstanceOf(ChunkedSapiEmitter::class, $container->get(EmitterInterface::class));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNothingIsEmittedAfterOtherOutput(): void
    {
        ob_start();
        echo 'stray output';

        try {
            (new ChunkedSapiEmitter())->emit(new Response());
            self::fail('Emitting after other output must be refused.');
        } catch (PreviousOutputExceptionInterface) {
            self::assertSame('stray output', ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @return array<string,array{string}>
     */
    public static function bodies(): array
    {
        return [
            'a page written into its body' => ['written'],
            'an empty body' => ['empty'],
            'a stream read halfway' => ['halfway'],
            'a stream of exactly two chunks' => ['two-chunks'],
            'a stream that cannot seek' => ['callback'],
            'a stream that cannot be read' => ['write-only'],
            'a private file' => ['private-file'],
        ];
    }

    /**
     * @dataProvider bodies
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testEveryResponseSendsTheSameBytesAsBefore(string $kind): void
    {
        $before = $this->output(new SapiEmitter(), $this->response($kind));
        $after = $this->output(new ChunkedSapiEmitter(), $this->response($kind));

        self::assertSame(strlen($before), strlen($after));
        self::assertSame($before, $after);
        self::assertSame($this->expected($kind), $after);
    }

    private function response(string $kind): ResponseInterface
    {
        $response = new Response();

        switch ($kind) {
            case 'written':
                $response->getBody()->write('<p>Bonjour</p>');
                return $response;
            case 'empty':
                return $response;
            case 'halfway':
                $stream = new Stream('php://temp', 'wb+');
                $stream->write(self::pattern(3 * ChunkedSapiEmitter::CHUNK_SIZE + 17));
                $stream->seek(1000);
                return $response->withBody($stream);
            case 'two-chunks':
                $stream = new Stream('php://temp', 'wb+');
                $stream->write(self::pattern(2 * ChunkedSapiEmitter::CHUNK_SIZE));
                return $response->withBody($stream);
            case 'callback':
                return $response->withBody(new CallbackStream(static function (string $tail): string {
                    echo 'data: live' . "\n\n";

                    return $tail;
                }, 'data: done'));
            case 'write-only':
                $path = $this->temporaryPath();
                return $response->withBody(new Stream($path, 'wb'));
            case 'private-file':
                $path = $this->temporaryPath();
                file_put_contents($path, self::pattern(ChunkedSapiEmitter::CHUNK_SIZE + 1));
                return new PrivateFileResponse(fopen($path, 'rb'), 'clip.mp4', false);
        }

        throw new \LogicException($kind);
    }

    private function expected(string $kind): string
    {
        return match ($kind) {
            'written' => '<p>Bonjour</p>',
            'empty', 'write-only' => '',
            'halfway' => self::pattern(3 * ChunkedSapiEmitter::CHUNK_SIZE + 17),
            'two-chunks' => self::pattern(2 * ChunkedSapiEmitter::CHUNK_SIZE),
            'callback' => "data: live\n\ndata: done",
            'private-file' => self::pattern(ChunkedSapiEmitter::CHUNK_SIZE + 1),
        };
    }

    private function output(EmitterInterface $emitter, ResponseInterface $response): string
    {
        ob_start();
        $emitter->emit($response);

        return (string) ob_get_clean();
    }

    /** Bytes that differ from one position to the next, so order counts. */
    private static function pattern(int $length): string
    {
        $bytes = '';
        for ($i = 0; strlen($bytes) < $length; $i++) {
            $bytes .= hash('sha256', (string) $i, true);
        }

        return substr($bytes, 0, $length);
    }

    private function temporaryPath(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'emit');
        $this->paths[] = $path;

        return $path;
    }

    /** A file of LARGE_SIZE bytes made without holding it in memory. */
    private function largeFile(): string
    {
        $path = $this->temporaryPath();
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, self::LARGE_SIZE);
        // Distinct bytes at both ends and in the middle, so a lost or
        // misplaced chunk changes the hash.
        foreach ([0, intdiv(self::LARGE_SIZE, 2) + 7, self::LARGE_SIZE - 4100] as $offset) {
            fseek($handle, $offset);
            fwrite($handle, self::pattern(4096) . pack('N', $offset));
        }
        fclose($handle);
        clearstatcache();
        self::assertSame(self::LARGE_SIZE, filesize($path));

        return $path;
    }
}
