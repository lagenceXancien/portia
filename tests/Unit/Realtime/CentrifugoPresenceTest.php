<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Infrastructure\CentrifugoPresence;
use Stringable;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Who listens on a channel, as Centrifugo's server API says it (answers copied from Centrifugo 6.10.4). */
final class CentrifugoPresenceTest extends TestCase
{
    private const KEY = 'k3y-0123456789-0123456789-012345';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $logs = [];

    public function testItAsksThePresenceStatsOfExactlyThatChannelWithTheKeyInTheHeader(): void
    {
        $this->presence(new MockResponse('{"result":{"num_clients":1,"num_users":1}}'))
            ->isPresent(new Channel(ChannelNamespace::Device, 'pc-42'));

        self::assertCount(1, $this->calls);
        self::assertSame('POST', $this->calls[0]['method']);
        self::assertSame('http://127.0.0.1:3701/api/presence_stats', $this->calls[0]['url']);
        self::assertSame(['channel' => 'device:pc-42'], json_decode($this->calls[0]['options']['body'], true));
        self::assertContains('X-API-Key: ' . self::KEY, $this->calls[0]['options']['headers']);
        self::assertStringNotContainsString(self::KEY, $this->calls[0]['url'] . $this->calls[0]['options']['body']);
        self::assertSame([], $this->logs);
    }

    public function testItNeverWaitsLongNorFollowsARedirectNorAProxy(): void
    {
        $this->presence(new MockResponse('{"result":{"num_clients":0,"num_users":0}}'), 'http://centrifugo:3701/api/')
            ->isPresent(new Channel(ChannelNamespace::Device, 'pc-42'));

        self::assertSame('http://centrifugo:3701/api/presence_stats', $this->calls[0]['url']);
        self::assertSame(0.5, (float) $this->calls[0]['options']['timeout']);
        self::assertSame(0.5, (float) $this->calls[0]['options']['max_duration']);
        self::assertSame(0, $this->calls[0]['options']['max_redirects']);
        self::assertSame('*', $this->calls[0]['options']['no_proxy']);
    }

    public function testPresentWhenAtLeastOneConnectionHearsTheChannel(): void
    {
        $channel = new Channel(ChannelNamespace::Device, 'pc-42');

        self::assertTrue($this->presence(new MockResponse('{"result":{"num_clients":1,"num_users":1}}'))->isPresent($channel));
        self::assertTrue($this->presence(new MockResponse('{"result":{"num_clients":3,"num_users":1}}'))->isPresent($channel));
        self::assertFalse($this->presence(new MockResponse('{"result":{"num_clients":0,"num_users":0}}'))->isPresent($channel));
        // Anything that is not a count of connections says nobody.
        self::assertFalse($this->presence(new MockResponse('{"result":{}}'))->isPresent($channel));
        self::assertFalse($this->presence(new MockResponse('{"result":{"num_clients":"1"}}'))->isPresent($channel));
    }

    /**
     * @dataProvider failures
     * @param Closure(): MockResponse $response
     */
    public function testAnEventServerThatFailsSaysNobodyAndLeavesATrace(Closure $response, string $failure): void
    {
        $present = $this->presence($response())->isPresent(new Channel(ChannelNamespace::Device, 'pc-42'));

        self::assertFalse($present);
        self::assertSame([
            str_starts_with($failure, 'code ')
                ? [
                    'level' => 'warning',
                    'message' => 'Realtime: the event server refused to say who is present.',
                    'context' => ['code' => (int) substr($failure, 5)],
                ]
                : [
                    'level' => 'warning',
                    'message' => 'Realtime: the event server did not say who is present.',
                    'context' => ['failure' => $failure],
                ],
        ], $this->logs);
    }

    /**
     * @dataProvider failures
     * @param Closure(): MockResponse $response
     */
    public function testAfterAFailureItAsksNothingMoreForAWhileAndSaysNobody(Closure $response): void
    {
        $presence = $this->presence([$response(), new MockResponse('{"result":{"num_clients":1,"num_users":1}}')]);

        $presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-42'));
        $present = $presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-43'));

        self::assertFalse($present);
        self::assertCount(1, $this->calls, 'a page with many computers waits for one failure only');
        self::assertCount(1, $this->logs);
    }

    public function testOnceTheQuietIsOverItIsAskedAgain(): void
    {
        $presence = $this->presence(
            [
                new MockResponse('', ['error' => 'Connection refused']),
                new MockResponse('{"result":{"num_clients":1,"num_users":1}}'),
            ],
            quiet: 0.0,
        );

        self::assertFalse($presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-42')));
        self::assertTrue($presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-42')));
        self::assertCount(2, $this->calls);
    }

    public function testAnEventServerThatAnswersIsAskedEachTime(): void
    {
        $presence = $this->presence([
            new MockResponse('{"result":{"num_clients":0,"num_users":0}}'),
            new MockResponse('{"result":{"num_clients":1,"num_users":1}}'),
        ]);

        self::assertFalse($presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-42')));
        self::assertTrue($presence->isPresent(new Channel(ChannelNamespace::Device, 'pc-43')));
        self::assertCount(2, $this->calls);
    }

    public function testTheSameInstanceLeavesAFailedEventServerAloneForThirtySeconds(): void
    {
        $now = 1000.0;
        $presence = $this->presence(
            [
                new MockResponse('', ['error' => 'Connection refused']),
                new MockResponse('{"result":{"num_clients":1,"num_users":1}}'),
            ],
            clock: static function () use (&$now): float {
                return $now;
            },
        );
        $channel = new Channel(ChannelNamespace::Device, 'pc-42');

        self::assertFalse($presence->isPresent($channel));
        $now = 1029.9;
        self::assertFalse($presence->isPresent($channel));
        self::assertCount(1, $this->calls, 'still quiet 29.9 seconds later');
        $now = 1030.0;
        self::assertTrue($presence->isPresent($channel));
        self::assertCount(2, $this->calls, 'asked again once the 30 seconds are over');
    }

    /** @return iterable<string, array{Closure(): MockResponse, string}> */
    public static function failures(): iterable
    {
        yield 'server down' => [
            static fn () => new MockResponse('', ['error' => 'Connection refused']),
            TransportException::class,
        ];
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
        yield 'server error' => [static fn () => new MockResponse('boom', ['http_code' => 500]), ServerException::class];
        yield 'not json' => [static fn () => new MockResponse('<html>'), JsonException::class];
        // What Centrifugo answers for a namespace without presence (measured on 6.10.4).
        yield 'presence off' => [
            static fn () => new MockResponse('{"error":{"code":108,"message":"not available"}}'),
            'code 108',
        ];
    }

    /** @param MockResponse|list<MockResponse> $responses the answers, in order */
    private function presence(
        MockResponse|array $responses,
        string $apiUrl = 'http://127.0.0.1:3701/api',
        float $quiet = CentrifugoPresence::QUIET_SECONDS,
        ?Closure $clock = null,
    ): CentrifugoPresence {
        $this->calls = [];
        $responses = is_array($responses) ? $responses : [$responses];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses) {
            $this->calls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses);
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

        return new CentrifugoPresence($client, $logger, $apiUrl, self::KEY, $quiet, $clock);
    }
}
