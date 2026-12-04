<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use Realtime\Infrastructure\CentrifugoSignal;
use Stringable;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CentrifugoSignalTest extends TestCase
{
    private const KEY = 'k3y-0123456789-0123456789-012345';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $logs = [];

    public function testARingIsOnePublicationThatSaysOnlyWhatKindOfThingChanged(): void
    {
        $this->signal(new MockResponse('{"result":{}}'))
            ->ring(new Channel(ChannelNamespace::Device, 'pc-42'), SignalKind::Jobs);

        self::assertCount(1, $this->calls);
        self::assertSame('POST', $this->calls[0]['method']);
        self::assertSame('http://127.0.0.1:3701/api/publish', $this->calls[0]['url']);
        self::assertSame(
            ['channel' => 'device:pc-42', 'data' => ['t' => 'jobs']],
            json_decode($this->calls[0]['options']['body'], true),
        );
        self::assertSame([], $this->logs);
    }

    public function testTheKeyTravelsInTheHeaderTheServerApiReads(): void
    {
        $this->signal(new MockResponse('{"result":{}}'))
            ->ring(new Channel(ChannelNamespace::Device, 'pc-42'), SignalKind::Policy);

        self::assertContains('X-API-Key: ' . self::KEY, $this->calls[0]['options']['headers']);
        self::assertContains('Content-Type: application/json', $this->calls[0]['options']['headers']);
        self::assertStringNotContainsString(self::KEY, $this->calls[0]['url']);
        self::assertStringNotContainsString(self::KEY, $this->calls[0]['options']['body']);
    }

    public function testTheApplicationNeverWaitsMoreThanHalfASecondAndNeverFollowsARedirect(): void
    {
        $this->signal(new MockResponse('{"result":{}}'))
            ->ring(new Channel(ChannelNamespace::Device, 'pc-42'), SignalKind::Jobs);

        self::assertSame(0.5, (float) $this->calls[0]['options']['timeout']);
        self::assertSame(0.5, (float) $this->calls[0]['options']['max_duration']);
        self::assertSame(0, $this->calls[0]['options']['max_redirects']);
    }

    public function testTheKeyNeverGoesThroughAProxySetForTheCallsThatLeaveTheMachine(): void
    {
        $this->signal(new MockResponse('{"result":{}}'))->disconnect(new Subject('device', 'pc-42'));

        self::assertSame('*', $this->calls[0]['options']['no_proxy']);
        self::assertNull($this->calls[0]['options']['proxy'] ?? null);
    }

    public function testATrailingSlashInTheConfiguredAddressDoesNotBreakTheCall(): void
    {
        $this->signal(new MockResponse('{"result":{}}'), 'http://centrifugo:3701/api/')
            ->ring(new Channel(ChannelNamespace::Mission, 'm1'), SignalKind::Jobs);

        self::assertSame('http://centrifugo:3701/api/publish', $this->calls[0]['url']);
    }

    public function testARevokedSubscriberIsDisconnectedWithACodeThatTellsItNotToComeBack(): void
    {
        $this->signal(new MockResponse('{"result":{}}'))->disconnect(new Subject('device', 'pc-42'));

        self::assertSame('http://127.0.0.1:3701/api/disconnect', $this->calls[0]['url']);
        self::assertSame(
            ['user' => 'device:pc-42', 'disconnect' => ['code' => 4501, 'reason' => 'refused']],
            json_decode($this->calls[0]['options']['body'], true),
        );
    }

    public function testTheCallerIsToldWhenTheEventServerTookTheSignal(): void
    {
        $signal = $this->signal(new MockResponse('{"result":{}}'));

        self::assertTrue($signal->ring(new Channel(ChannelNamespace::Device, 'pc-42'), SignalKind::Jobs));
        self::assertTrue($signal->disconnect(new Subject('device', 'pc-42')));
    }

    /**
     * @dataProvider failures
     * @param Closure(): MockResponse $response
     */
    public function testAnEventServerThatFailsNeverBreaksTheCallerAndLeavesATrace(
        Closure $response,
        string $failure,
    ): void {
        $signal = $this->signal($response);

        $rung = $signal->ring(new Channel(ChannelNamespace::Device, 'pc-42'), SignalKind::Jobs);
        $disconnected = $signal->disconnect(new Subject('device', 'pc-42'));

        self::assertFalse($rung, 'The caller is told the event server did not take the ring.');
        self::assertFalse($disconnected, 'The caller is told the subscriber may still be connected.');
        self::assertCount(2, $this->calls);
        self::assertSame(['warning', 'warning'], array_column($this->logs, 'level'));
        self::assertSame(['publish', 'disconnect'], array_column(array_column($this->logs, 'context'), 'method'));
        // Both calls met the failure the case is about, not a leftover of the first one.
        foreach ($this->logs as $line) {
            self::assertSame($failure, $line['context']['failure'] ?? 'code ' . $line['context']['code']);
            self::assertSame(
                isset($line['context']['code'])
                    ? 'Realtime: the event server refused a signal.'
                    : 'Realtime: the event server did not take a signal.',
                $line['message'],
            );
        }
        self::assertStringNotContainsString(self::KEY, json_encode($this->logs, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{Closure(): MockResponse, string}> */
    public static function failures(): iterable
    {
        yield 'server down' => [
            static fn () => new MockResponse('', ['error' => 'Connection refused']),
            TransportException::class,
        ];
        // An empty chunk is how the client is told nothing came in time.
        yield 'timeout' => [
            static fn () => new MockResponse((static function () {
                yield '';
            })()),
            TimeoutException::class,
        ];
        yield 'wrong key' => [
            static fn () => new MockResponse('{"error":"unauthorized"}', ['http_code' => 401]),
            ClientException::class,
        ];
        yield 'server error' => [
            static fn () => new MockResponse('boom', ['http_code' => 500]),
            ServerException::class,
        ];
        yield 'not json' => [static fn () => new MockResponse('<html>'), JsonException::class];
        yield 'refused by the server' => [
            static fn () => new MockResponse('{"error":{"code":102,"message":"unknown channel"}}'),
            'code 102',
        ];
    }

    /** @param MockResponse|Closure(): MockResponse $response */
    private function signal(
        MockResponse|Closure $response,
        string $apiUrl = 'http://127.0.0.1:3701/api',
    ): CentrifugoSignal {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response) {
            $this->calls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            // A response is read once: each call gets its own.
            return $response instanceof Closure ? $response() : clone $response;
        });

        $logger = new class ($this->logs) extends AbstractLogger {
            /** @param list<array{level: mixed, message: string, context: array<mixed>}> $logs */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return new CentrifugoSignal($client, $logger, $apiUrl, self::KEY);
    }
}
