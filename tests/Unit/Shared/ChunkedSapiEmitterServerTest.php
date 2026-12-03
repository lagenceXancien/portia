<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A large download through a real SAPI (PHP's built-in server): the client
 * gets the status, the headers and every byte, and the emitter's memory stays
 * the size of a chunk. In the CLI tests header() does nothing, so only a
 * server shows the headers are still sent.
 *
 * A built-in server that cannot be started fails the test, with the reason:
 * it never passes without having downloaded anything.
 */
final class ChunkedSapiEmitterServerTest extends TestCase
{
    /** Over a hundred MB, not a multiple of the chunk size. */
    private const SIZE = 160 * 1048576 + 4321;

    private const MEMORY_BUDGET = 4 * 1048576;

    private string $file = '';
    private string $log = '';
    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(1);
        foreach ([$this->file, $this->log] as $path) {
            if ($path !== '' && is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testALargeDownloadReachesTheClientWholeWithItsHeadersAndBoundedMemory(): void
    {
        $base = $this->startServer();
        $expected = hash_file('sha256', $this->file);

        [$status, $headers, $length, $hash] = $this->download($base . '/?emitter=chunked');

        self::assertSame(200, $status);
        self::assertSame('application/octet-stream', $headers['content-type'] ?? null);
        self::assertSame((string) self::SIZE, $headers['content-length'] ?? null);
        self::assertSame(
            'attachment; filename="Mon_Espace_Chien_ete_2026-11-11.mp4"; '
            . "filename*=UTF-8''Mon%20Espace_Chien%20%C3%A9t%C3%A9_2026-11-11.mp4",
            $headers['content-disposition'] ?? null,
        );
        self::assertSame('private, no-store, max-age=0', $headers['cache-control'] ?? null);
        self::assertSame(self::SIZE, $length);
        self::assertSame($expected, $hash, 'The client gets the bytes of the file.');

        $used = $this->loggedMemory('chunked');
        self::assertLessThan(self::MEMORY_BUDGET, $used, sprintf('Emitting used %.1f MB.', $used / 1048576));
    }

    /** A status other than 200 and its range headers reach the client. */
    public function testAByteRangeKeepsItsStatusAndHeaders(): void
    {
        $base = $this->startServer(false);

        [$status, $headers, $length, $hash] = $this->download($base . '/?part=1');

        self::assertSame(206, $status);
        self::assertSame('bytes 10-19/100', $headers['content-range'] ?? null);
        self::assertSame('video/mp4', $headers['content-type'] ?? null);
        self::assertSame(10, $length);
        self::assertSame(hash('sha256', '0123456789'), $hash);
    }

    /** A status no header carries is still sent, by the status line. */
    public function testAStatusWithoutHeadersReachesTheClient(): void
    {
        $base = $this->startServer(false);

        [$status, , $length] = $this->download($base . '/?missing=1');

        self::assertSame(404, $status);
        self::assertSame(0, $length);
    }

    /** The measure can see a whole file held in memory: the vendor emitter's. */
    public function testTheMeasureSeesTheWholeFileTheVendorEmitterHolds(): void
    {
        $base = $this->startServer();

        [, , $length] = $this->download($base . '/?emitter=vendor');

        self::assertSame(self::SIZE, $length);
        self::assertGreaterThan(self::SIZE, $this->loggedMemory('vendor'));
    }

    private function startServer(bool $withFile = true): string
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'emitlog');
        if ($withFile) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'emit');
            $handle = fopen($this->file, 'wb');
            self::assertNotFalse($handle);
            ftruncate($handle, self::SIZE);
            // Distinct bytes at both ends and in the middle, so a lost chunk changes the hash.
            foreach ([0, intdiv(self::SIZE, 2) + 7, self::SIZE - 40] as $offset) {
                fseek($handle, $offset);
                fwrite($handle, hash('sha256', (string) $offset, true) . pack('N', $offset));
            }
            fclose($handle);
        }

        $socket = @stream_socket_server('tcp://127.0.0.1:0', $code, $error);
        if ($socket === false) {
            self::fail("No free local port for PHP's built-in server ($code: $error).");
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $this->server = new Process(
            [
                PHP_BINARY, '-d', 'output_buffering=4096',
                '-S', $address, dirname(__DIR__, 2) . '/Fixtures/emit-private-file.php',
            ],
            null,
            ['EMIT_FILE' => $this->file, 'EMIT_LOG' => $this->log],
        );
        $this->server->start();

        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', (int) substr($address, strrpos($address, ':') + 1), $code, $error, 0.1);
            if ($probe !== false) {
                fclose($probe);
                return 'http://' . $address;
            }
            if (!$this->server->isRunning()) {
                break;
            }
            usleep(100000);
        }

        self::fail(sprintf(
            "PHP's built-in server did not answer on %s within 5 s (%s). Its output: %s",
            $address,
            $this->server->isRunning() ? 'still running' : 'exited with code ' . $this->server->getExitCode(),
            trim($this->server->getErrorOutput() . $this->server->getOutput()) ?: '(none)',
        ));
    }

    /**
     * @return array{int, array<string,string>, int, string}
     */
    private function download(string $url): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 120]]);
        $stream = fopen($url, 'rb', false, $context);
        self::assertNotFalse($stream);

        $status = 0;
        $headers = [];
        foreach (stream_get_meta_data($stream)['wrapper_data'] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $match)) {
                $status = (int) $match[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
        }

        $hash = hash_init('sha256');
        $length = 0;
        while (!feof($stream)) {
            $chunk = (string) fread($stream, 1048576);
            hash_update($hash, $chunk);
            $length += strlen($chunk);
        }
        fclose($stream);

        return [$status, $headers, $length, hash_final($hash)];
    }

    private function loggedMemory(string $emitter): int
    {
        // The script logs after the last byte; give it a moment to write.
        for ($i = 0; $i < 50; $i++) {
            foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $entry = json_decode($line, true);
                if (($entry['emitter'] ?? null) === $emitter) {
                    return (int) $entry['used'];
                }
            }
            usleep(100000);
            clearstatcache();
        }

        self::fail('The server logged no memory for ' . $emitter . ': ' . $this->server?->getErrorOutput());
    }
}
