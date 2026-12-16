<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\ConnectionProxy;
use Realtime\Domain\ChannelNamespace;
use Realtime\Infrastructure\Centrifugo\ProxyRequestHandler;
use Realtime\Infrastructure\Centrifugo\ProxyWorker;
use RoadRunner\Centrifugal\Proxy\DTO\V1 as Wire;
use RoadRunner\Centrifugo\CentrifugoWorker;
use RoadRunner\Centrifugo\Request\RequestFactory;
use Shared\Infrastructure\Collections\ServiceCollection;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\WorkerInterface;
use Tests\Support\RealtimeTokenAuthenticator;

/** The worker is fed the payloads RoadRunner would hand it, one after the other, until none is left. */
final class ProxyWorkerTest extends TestCase
{
    private RealtimeTokenAuthenticator $devices;
    private ProxyWorker $proxyWorker;
    private WorkerInterface $roadRunner;

    protected function setUp(): void
    {
        $this->devices = new RealtimeTokenAuthenticator(['device-token' => 'pc-42'], ChannelNamespace::Device);
        $services = new ServiceCollection(new Container());
        $services->add('device', $this->devices, ConnectionAuthenticatorInterface::class);

        $this->proxyWorker = new ProxyWorker(new ProxyRequestHandler(
            new ConnectionProxy($services),
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
        ));

        $this->roadRunner = new class implements WorkerInterface {
            /** @var list<Payload> */
            public array $questions = [];

            /** @var list<string> */
            public array $answers = [];

            public function waitPayload(): ?Payload
            {
                return array_shift($this->questions);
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
                return $this->questions !== [];
            }

            public function getPayload(?string $class = null): ?Payload
            {
                return null;
            }
        };
    }

    public function testEveryQuestionIsAnsweredUntilRoadRunnerHasNoMore(): void
    {
        $this->roadRunner->questions = [$this->connect('device-token'), $this->connect('nope'), $this->refresh()];

        $this->serve();

        self::assertCount(3, $this->roadRunner->answers);
        self::assertSame('device:pc-42', $this->connectAnswer(0)->getResult()->getUser());
        self::assertSame(4501, $this->connectAnswer(1)->getDisconnect()->getCode());
        self::assertFalse($this->refreshAnswer(2)->getResult()->getExpired());
    }

    public function testAConnectionIsAskedAboutAgainAQuarterOfAnHourAfterTheQuestionNotAfterTheWorkerStarted(): void
    {
        $this->roadRunner->questions = [$this->connect('device-token'), $this->refresh()];

        $before = time();
        $this->serve();
        $after = time();

        foreach (
            [
                (int) $this->connectAnswer(0)->getResult()->getExpireAt(),
                (int) $this->refreshAnswer(1)->getResult()->getExpireAt(),
            ] as $expiresAt
        ) {
            self::assertGreaterThanOrEqual($before + 900, $expiresAt);
            self::assertLessThanOrEqual($after + 900, $expiresAt);
        }
    }

    public function testAWorkerThatCouldNotAnswerLeavesTheNextQuestionToItsReplacement(): void
    {
        $this->devices->broken = true;
        $this->roadRunner->questions = [$this->connect('device-token'), $this->refresh()];

        $this->serve();

        self::assertCount(1, $this->roadRunner->answers);
        self::assertSame(4001, $this->connectAnswer(0)->getDisconnect()->getCode());
        self::assertCount(1, $this->roadRunner->questions, 'RoadRunner hands it to the worker it starts next.');
    }

    private function serve(): void
    {
        $this->proxyWorker->serve(new CentrifugoWorker($this->roadRunner, new RequestFactory($this->roadRunner)));
    }

    private function connect(string $token): Payload
    {
        $question = new Wire\ConnectRequest();
        $question->setClient('c1');
        $question->setTransport('uni_sse');

        return new Payload($question->serializeToString(), json_encode(
            ['type' => ['connect'], 'authorization' => ['Bearer ' . $token]],
            JSON_THROW_ON_ERROR,
        ));
    }

    private function refresh(): Payload
    {
        $question = new Wire\RefreshRequest();
        $question->setClient('c1');
        $question->setUser('device:pc-42');

        return new Payload($question->serializeToString(), json_encode(['type' => ['refresh']], JSON_THROW_ON_ERROR));
    }

    private function connectAnswer(int $position): Wire\ConnectResponse
    {
        $answer = new Wire\ConnectResponse();
        $answer->mergeFromString($this->roadRunner->answers[$position]);

        return $answer;
    }

    private function refreshAnswer(int $position): Wire\RefreshResponse
    {
        $answer = new Wire\RefreshResponse();
        $answer->mergeFromString($this->roadRunner->answers[$position]);

        return $answer;
    }
}
