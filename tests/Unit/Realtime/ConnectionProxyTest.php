<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\ConnectionProxy;
use Realtime\Domain\ChannelNamespace;
use RuntimeException;
use Shared\Infrastructure\Collections\ServiceCollection;
use Tests\Support\RealtimeTokenAuthenticator;

final class ConnectionProxyTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private RealtimeTokenAuthenticator $devices;
    private RealtimeTokenAuthenticator $sessions;
    private ConnectionProxy $proxy;

    protected function setUp(): void
    {
        $this->devices = new RealtimeTokenAuthenticator(['device-token' => 'pc-42'], ChannelNamespace::Device);
        $this->sessions = new RealtimeTokenAuthenticator(['session-token' => '42'], ChannelNamespace::User);

        $services = new ServiceCollection(new Container());
        $services->add('device', $this->devices, ConnectionAuthenticatorInterface::class);
        $services->add('session', $this->sessions, ConnectionAuthenticatorInterface::class);
        $this->proxy = new ConnectionProxy($services);
    }

    public function testWithoutAnyAuthenticatorNobodyConnects(): void
    {
        $proxy = new ConnectionProxy(new ServiceCollection(new Container()));

        self::assertNull($proxy->connect($this->bearer('device-token'), self::NOW));
        self::assertNull($proxy->refresh('device:pc-42', self::NOW));
    }

    public function testUnknownCredentialsDoNotConnect(): void
    {
        self::assertNull($this->proxy->connect($this->bearer('nope'), self::NOW));
        self::assertNull($this->proxy->connect(new ConnectionAttempt([]), self::NOW));
    }

    public function testAKnownSubscriberHearsOnlyTheChannelsItsAuthenticatorChose(): void
    {
        $connection = $this->proxy->connect($this->bearer('device-token'), self::NOW);

        self::assertNotNull($connection);
        self::assertSame('device:pc-42', $connection->subject->user());
        self::assertSame(['device:pc-42'], $connection->channelNames());
    }

    public function testTheKindOfASubscriberIsTheNameOfTheAuthenticatorThatLetItIn(): void
    {
        $connection = $this->proxy->connect($this->bearer('session-token'), self::NOW);

        self::assertNotNull($connection);
        self::assertSame('session:42', $connection->subject->user());
        self::assertSame(['user:42'], $connection->channelNames());
    }

    public function testAConnectionIsAskedAboutAgainAQuarterOfAnHourLater(): void
    {
        $connection = $this->proxy->connect($this->bearer('device-token'), self::NOW);

        self::assertSame(self::NOW + 900, $connection?->expiresAt);
        self::assertSame(self::NOW + 900, $this->proxy->refresh('device:pc-42', self::NOW));
    }

    public function testARevokedSubscriberDoesNotGoOn(): void
    {
        $this->devices->revoked = ['pc-42'];

        self::assertNull($this->proxy->refresh('device:pc-42', self::NOW));
    }

    public function testOnlyTheAuthenticatorOfItsKindSaysWhetherASubscriberGoesOn(): void
    {
        // The session 42 is revoked; a computer that happens to be called 42 is not a session.
        $this->sessions->revoked = ['42'];

        self::assertNull($this->proxy->refresh('session:42', self::NOW));
        self::assertSame([], $this->devices->asked);
        self::assertSame(['42'], $this->sessions->asked);
    }

    /** @dataProvider unknownUsers */
    public function testAConnectionThatNoAuthenticatorOpenedDoesNotGoOn(string $user): void
    {
        self::assertNull($this->proxy->refresh($user, self::NOW));
        self::assertSame([], $this->devices->asked);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownUsers(): iterable
    {
        yield 'anonymous' => [''];
        yield 'no kind' => ['pc-42'];
        yield 'unknown kind' => ['robot:pc-42'];
        yield 'no identifier' => ['device:'];
        yield 'malformed identifier' => ['device:pc-42:admin'];
    }

    public function testAnAuthenticatorThatFailsIsNeverTakenForAnAnswer(): void
    {
        $this->devices->broken = true;

        try {
            $this->proxy->connect($this->bearer('device-token'), self::NOW);
            self::fail('A failure must not connect anybody.');
        } catch (RuntimeException) {
        }

        $this->expectException(RuntimeException::class);
        $this->proxy->refresh('device:pc-42', self::NOW);
    }

    private function bearer(string $token): ConnectionAttempt
    {
        return new ConnectionAttempt(['authorization' => ['Bearer ' . $token]]);
    }
}
