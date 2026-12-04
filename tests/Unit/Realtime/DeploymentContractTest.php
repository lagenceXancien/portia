<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use PHPUnit\Framework\TestCase;
use Realtime\Domain\ChannelNamespace;

/**
 * What the application takes for granted about the Centrifugo it is deployed with
 * (deploy/realtime/centrifugo.json): nothing else checks it before production.
 */
final class DeploymentContractTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $centrifugo;

    protected function setUp(): void
    {
        $this->centrifugo = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/realtime/centrifugo.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    public function testCentrifugoKnowsEveryChannelTheApplicationCanRing(): void
    {
        $known = array_column($this->centrifugo['channel']['namespaces'], 'name');
        $rung = array_map(static fn (ChannelNamespace $namespace): string => $namespace->value, ChannelNamespace::cases());

        sort($known);
        sort($rung);

        // A signal to a namespace Centrifugo does not know is refused, and a signal never fails loudly.
        self::assertSame($rung, $known);
    }

    public function testNoSubscriberChoosesWhatItHears(): void
    {
        foreach ($this->centrifugo['channel']['namespaces'] as $namespace) {
            self::assertSame(['name'], array_keys($namespace), 'A namespace option opens a right to subscribers.');
        }
        self::assertArrayNotHasKey('without_namespace', $this->centrifugo['channel']);
    }

    public function testTheApplicationIsAskedAboutEveryConnectionWithItsCredentials(): void
    {
        $proxy = $this->centrifugo['client']['proxy'];

        self::assertTrue($proxy['connect']['enabled']);
        self::assertTrue($proxy['refresh']['enabled']);
        self::assertContains('Authorization', $proxy['connect']['http_headers']);
        self::assertArrayNotHasKey('allow_anonymous_connect_without_token', $this->centrifugo['client']);
        self::assertArrayNotHasKey('insecure', $this->centrifugo['client']);
    }

    public function testOnlyTheListeningDoorIsOpenToSubscribers(): void
    {
        self::assertTrue($this->centrifugo['uni_sse']['enabled']);
        self::assertTrue($this->centrifugo['websocket']['disabled']);
        foreach (['sse', 'http_stream', 'webtransport', 'uni_websocket', 'uni_http_stream', 'uni_grpc', 'admin'] as $door) {
            self::assertArrayNotHasKey($door, $this->centrifugo, $door . ' is off unless somebody turns it on.');
        }
    }

    public function testTheApiIsServedOnItsOwnPortOfTheMachineOnly(): void
    {
        $server = $this->centrifugo['http_server'];

        self::assertSame('127.0.0.1', $server['address']);
        self::assertSame('127.0.0.1', $server['internal_address']);
        self::assertNotSame((string) $server['port'], (string) $server['internal_port']);
        self::assertNotSame('', (string) $server['internal_port']);
    }

    public function testTheFileHoldsNoSecret(): void
    {
        self::assertArrayNotHasKey('http_api', $this->centrifugo, 'The key comes from the environment.');
    }
}
