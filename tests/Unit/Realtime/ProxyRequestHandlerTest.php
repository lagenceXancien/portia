<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\ConnectionProxy;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Infrastructure\Centrifugo\ProxyRequestHandler;
use RoadRunner\Centrifugal\Proxy\DTO\V1 as Wire;
use RoadRunner\Centrifugo\Request\RequestFactory;
use RoadRunner\Centrifugo\Request\RequestInterface;
use RuntimeException;
use Shared\Infrastructure\Collections\ServiceCollection;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\WorkerInterface;
use Stringable;
use Tests\Support\RealtimeTokenAuthenticator;

/**
 * The handler is driven with the very bytes RoadRunner hands to a worker, and judged on the bytes it
 * hands back: what Centrifugo will read.
 */
final class ProxyRequestHandlerTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private RealtimeTokenAuthenticator $devices;
    private ProxyRequestHandler $handler;
    private WorkerInterface $worker;

    /** @var list<array{level: mixed, context: array<mixed>}> */
    private array $logs = [];

    private int $cleared = 0;

    protected function setUp(): void
    {
        $this->devices = new RealtimeTokenAuthenticator(['device-token' => 'pc-42'], ChannelNamespace::Device);
        $services = new ServiceCollection(new Container());
        $services->add('device', $this->devices, ConnectionAuthenticatorInterface::class);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('clear')->willReturnCallback(function (): void {
            ++$this->cleared;
        });

        $logger = new class ($this->logs) extends AbstractLogger {
            /** @param list<array{level: mixed, context: array<mixed>}> $logs */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = ['level' => $level, 'context' => $context];
            }
        };

        $this->handler = new ProxyRequestHandler(new ConnectionProxy($services), $entityManager, $logger);
        $this->worker = new class implements WorkerInterface {
            /** @var list<string> */
            public array $answers = [];

            public function waitPayload(): ?Payload
            {
                return null;
            }

            public function respond(Payload $payload): void
            {
                $this->answers[] = $payload->body;
            }

            public function error(string $error): void
            {
            }

            public function stop(): void
            {
            }

            public function hasPayload(?string $class = null): bool
            {
                return false;
            }

            public function getPayload(?string $class = null): ?Payload
            {
                return null;
            }
        };
    }

    public function testAKnownComputerIsConnectedToItsOwnChannelForAQuarterOfAnHour(): void
    {
        $keepGoing = $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);

        $answer = $this->connectAnswer();
        self::assertTrue($keepGoing);
        self::assertFalse($answer->hasDisconnect());
        self::assertFalse($answer->hasError());
        self::assertSame('device:pc-42', $answer->getResult()->getUser());
        self::assertSame(self::NOW + 900, (int) $answer->getResult()->getExpireAt());
        self::assertSame(['device:pc-42'], iterator_to_array($answer->getResult()->getChannels()));
    }

    public function testASubscriberGrantedSeveralChannelsIsSubscribedToEachOfThemAndToNoOther(): void
    {
        $this->devices->alsoHeard = [
            new Channel(ChannelNamespace::User, 'u-7'),
            new Channel(ChannelNamespace::Mission, 'm-3'),
        ];

        $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);

        self::assertSame(
            ['device:pc-42', 'user:u-7', 'mission:m-3'],
            iterator_to_array($this->connectAnswer()->getResult()->getChannels()),
        );
    }

    /**
     * @dataProvider strangers
     * @param array<string, list<string>> $headers
     */
    public function testAStrangerIsClosedWithACodeThatTellsItNotToComeBack(array $headers): void
    {
        $keepGoing = $this->handler->handle($this->connect($headers), self::NOW);

        $answer = $this->connectAnswer();
        self::assertTrue($keepGoing);
        self::assertFalse($answer->hasResult());
        self::assertSame(4501, $answer->getDisconnect()->getCode());
        self::assertSame('refused', $answer->getDisconnect()->getReason());
    }

    /** @return iterable<string, array{array<string, list<string>>}> */
    public static function strangers(): iterable
    {
        yield 'no credentials' => [[]];
        yield 'unknown token' => [['authorization' => ['Bearer nope']]];
    }

    public function testAnApplicationThatCannotAnswerNeverLetsAnybodyIn(): void
    {
        $this->devices->broken = true;

        $keepGoing = $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);

        $answer = $this->connectAnswer();
        self::assertFalse($keepGoing, 'The worker leaves: a fresh one gets a fresh database connection.');
        self::assertFalse($answer->hasResult());
        self::assertSame(4001, $answer->getDisconnect()->getCode());
        self::assertSame('unavailable', $answer->getDisconnect()->getReason());
        self::assertSame(['error'], array_column($this->logs, 'level'));
    }

    public function testAConnectionThatMayGoOnIsAskedAboutAgainLater(): void
    {
        $keepGoing = $this->handler->handle($this->refresh('device:pc-42'), self::NOW);

        $answer = $this->refreshAnswer();
        self::assertTrue($keepGoing);
        self::assertFalse($answer->getResult()->getExpired());
        self::assertSame(self::NOW + 900, (int) $answer->getResult()->getExpireAt());
    }

    /** @dataProvider overConnections */
    public function testAConnectionThatMayNotGoOnIsExpired(string $user): void
    {
        $this->devices->revoked = ['pc-42'];

        $keepGoing = $this->handler->handle($this->refresh($user), self::NOW);

        self::assertTrue($keepGoing);
        self::assertTrue($this->refreshAnswer()->getResult()->getExpired());
    }

    /** @return iterable<string, array{string}> */
    public static function overConnections(): iterable
    {
        yield 'revoked' => ['device:pc-42'];
        yield 'unknown kind' => ['robot:pc-42'];
        yield 'anonymous' => [''];
    }

    public function testWhenTheDatabaseIsAwayAnOpenConnectionGetsAShortDelayNotAFullPeriod(): void
    {
        $this->devices->databaseAway = true;

        $keepGoing = $this->handler->handle($this->refresh('device:pc-42'), self::NOW);

        $answer = $this->refreshAnswer();
        self::assertFalse($keepGoing);
        self::assertFalse($answer->getResult()->getExpired());
        self::assertSame(self::NOW + 60, (int) $answer->getResult()->getExpireAt());
        self::assertSame(['error'], array_column($this->logs, 'level'));
    }

    public function testAnAuthenticatorThatFailsForAnotherReasonNeverKeepsAConnectionOpen(): void
    {
        // It would fail the same way at every question: a revoked computer would stay for ever.
        $this->devices->broken = true;

        $keepGoing = $this->handler->handle($this->refresh('device:pc-42'), self::NOW);

        $answer = $this->refreshAnswer();
        self::assertFalse($keepGoing);
        self::assertTrue($answer->getResult()->getExpired());
        self::assertSame(0, (int) $answer->getResult()->getExpireAt());
        self::assertSame(['error'], array_column($this->logs, 'level'));
    }

    public function testADatabaseThatIsAwayNeverLetsAnybodyIn(): void
    {
        $this->devices->databaseAway = true;

        $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);

        $answer = $this->connectAnswer();
        self::assertFalse($answer->hasResult());
        self::assertSame(4001, $answer->getDisconnect()->getCode());
    }

    public function testWhatAFailureSaysNeverReachesTheLogOnlyWhatItIsAndWhereItHappened(): void
    {
        $this->devices->broken = true;

        $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);
        $this->worker->answers = [];
        $this->handler->handle($this->refresh('device:pc-42'), self::NOW);

        $logged = json_encode($this->logs, JSON_THROW_ON_ERROR);
        self::assertCount(2, $this->logs);
        self::assertStringNotContainsString('device-token', $logged, 'A database error quotes the token.');
        self::assertStringNotContainsString('SQLSTATE', $logged);
        self::assertSame(['connect', 'refresh'], array_column(array_column($this->logs, 'context'), 'question'));
        self::assertSame(
            ['RuntimeException', 'RuntimeException'],
            array_column(array_column($this->logs, 'context'), 'failure'),
        );
        $where = array_column(array_column($this->logs, 'context'), 'at');
        self::assertCount(2, $where);
        foreach ($where as $at) {
            self::assertMatchesRegularExpression('/\ARealtimeTokenAuthenticator\.php:\d+\z/', $at);
        }
    }

    public function testNothingReadForOneQuestionIsKeptForTheNext(): void
    {
        $this->handler->handle($this->connect(['authorization' => ['Bearer device-token']]), self::NOW);
        $this->handler->handle($this->refresh('device:pc-42'), self::NOW);
        $this->devices->broken = true;
        $this->handler->handle($this->refresh('device:pc-42'), self::NOW);

        self::assertSame(3, $this->cleared);
    }

    public function testAQuestionTheApplicationDoesNotProxyIsAnsweredByAnErrorNotByAYes(): void
    {
        $question = new Wire\SubscribeRequest();
        $question->setUser('device:pc-42');
        $question->setChannel('device:pc-43');

        $keepGoing = $this->handler->handle($this->request('subscribe', $question->serializeToString()), self::NOW);

        $answer = new Wire\SubscribeResponse();
        $answer->mergeFromString($this->lastAnswer());
        self::assertTrue($keepGoing);
        self::assertFalse($answer->hasResult());
        self::assertSame(400, $answer->getError()->getCode());
    }

    public function testAQuestionThatCannotBeReadStopsTheWorkerWithoutAnAnswer(): void
    {
        $unreadable = (new RequestFactory($this->worker))->createFromException(new RuntimeException('broken pipe'));

        self::assertFalse($this->handler->handle($unreadable, self::NOW));
        self::assertSame([], $this->worker->answers);
        self::assertSame(['error'], array_column($this->logs, 'level'));
    }

    /** @param array<string, list<string>> $headers */
    private function connect(array $headers): RequestInterface
    {
        $question = new Wire\ConnectRequest();
        $question->setClient('c1');
        $question->setTransport('uni_sse');

        return $this->request('connect', $question->serializeToString(), $headers);
    }

    private function refresh(string $user): RequestInterface
    {
        $question = new Wire\RefreshRequest();
        $question->setClient('c1');
        $question->setUser($user);

        return $this->request('refresh', $question->serializeToString());
    }

    /** @param array<string, list<string>> $headers */
    private function request(string $type, string $body, array $headers = []): RequestInterface
    {
        return (new RequestFactory($this->worker))->createFromPayload(new Payload(
            $body,
            json_encode(['type' => [$type]] + $headers, JSON_THROW_ON_ERROR),
        ));
    }

    private function connectAnswer(): Wire\ConnectResponse
    {
        $answer = new Wire\ConnectResponse();
        $answer->mergeFromString($this->lastAnswer());

        return $answer;
    }

    private function refreshAnswer(): Wire\RefreshResponse
    {
        $answer = new Wire\RefreshResponse();
        $answer->mergeFromString($this->lastAnswer());

        return $answer;
    }

    private function lastAnswer(): string
    {
        self::assertCount(1, $this->worker->answers, 'Each question gets exactly one answer.');

        return $this->worker->answers[0];
    }
}
