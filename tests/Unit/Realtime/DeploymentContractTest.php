<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use PHPUnit\Framework\TestCase;
use Realtime\Domain\ChannelNamespace;
use Symfony\Component\Yaml\Yaml;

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
        $rung = array_column(ChannelNamespace::cases(), 'value');

        sort($known);
        sort($rung);

        // A signal to a namespace Centrifugo does not know is refused, and a signal never fails loudly.
        self::assertSame($rung, $known);
    }

    public function testNoSubscriberChoosesWhatItHears(): void
    {
        foreach ($this->centrifugo['channel']['namespaces'] as $namespace) {
            // Presence only lets the server API count who listens: reading it from a subscriber would take an
            // "allow_presence_…" option, and a listening connection sends no command anyway.
            $options = array_diff(array_keys($namespace), ['name', 'presence']);
            self::assertSame([], array_values($options), 'A namespace option opens a right to subscribers.');
        }
        self::assertArrayNotHasKey('without_namespace', $this->centrifugo['channel']);
    }

    /**
     * A computer that listens is online for the Chat because Centrifugo counts it on its channel: without
     * presence the server API answers "not available" (108) and every such computer looks offline. A
     * person's channel is counted too: whether one of their browsers listens right now.
     */
    public function testCentrifugoCountsWhoListensOnTheChannelOfAComputerAndOfAPerson(): void
    {
        $presence = array_column($this->centrifugo['channel']['namespaces'], 'presence', 'name');

        self::assertSame(['device' => true, 'user' => true], $presence);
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

    /**
     * Every header passed on is something an authenticator may trust or must check: the token of a
     * computer, the session cookie of a browser with the origin of its page (the session authenticator
     * refuses a cookie without the site's own origin), and the address Nginx saw
     * (docs/infrastructure/REALTIME.md, § 9).
     */
    public function testTheApplicationIsShownTheCredentialsTheOriginAndTheAddressAndNothingElse(): void
    {
        $proxy = $this->centrifugo['client']['proxy'];

        self::assertSame(['Authorization', 'Cookie', 'Origin', 'X-Real-Ip'], $proxy['connect']['http_headers']);
        self::assertArrayNotHasKey('http_headers', $proxy['refresh']);
    }

    public function testOnAVpsCentrifugoAsksItsQuestionsWhereTheWorkersListen(): void
    {
        $roadRunner = Yaml::parseFile(dirname(__DIR__, 3) . '/deploy/realtime/roadrunner.yaml');
        $listening = $roadRunner['centrifuge']['proxy_address'];
        self::assertSame(
            1,
            preg_match('/\A\$\{REALTIME_PROXY_ADDRESS:-tcp:\/\/([^}]+)\}\z/', $listening, $found),
            'Unless told otherwise, the workers listen on an address written here.',
        );

        $proxy = $this->centrifugo['client']['proxy'];
        self::assertSame('grpc://' . $found[1], $proxy['connect']['endpoint']);
        self::assertSame('grpc://' . $found[1], $proxy['refresh']['endpoint']);
        self::assertStringStartsWith('127.0.0.1:', $found[1], 'The workers answer this machine only.');
    }

    public function testInDockerCentrifugoAsksItsQuestionsWhereTheWorkersListen(): void
    {
        $services = Yaml::parseFile(dirname(__DIR__, 3) . '/docker-compose.yml')['services'];
        $port = (int) parse_url($services['app']['environment']['REALTIME_PROXY_ADDRESS'], PHP_URL_PORT);

        self::assertGreaterThan(0, $port);
        foreach (['CONNECT', 'REFRESH'] as $question) {
            self::assertSame(
                'grpc://app:' . $port,
                $services['centrifugo']['environment']['CENTRIFUGO_CLIENT_PROXY_' . $question . '_ENDPOINT'],
            );
        }
    }

    public function testOnlyTheListeningDoorIsOpenToSubscribers(): void
    {
        self::assertTrue($this->centrifugo['uni_sse']['enabled']);
        self::assertTrue($this->centrifugo['websocket']['disabled']);
        $doors = ['sse', 'http_stream', 'webtransport', 'uni_websocket', 'uni_http_stream', 'uni_grpc', 'admin'];
        foreach ($doors as $door) {
            self::assertArrayNotHasKey($door, $this->centrifugo, $door . ' is off unless somebody turns it on.');
        }
    }

    /**
     * The application is the only one to say who connects and to what. Centrifugo has other ways in
     * (its own tokens, a user id read from a header, personal channels, questions proxied per channel,
     * a gRPC API, a debug door): each one is off as long as its section is absent, so a section that
     * appears here must be weighed before this list grows.
     */
    public function testNothingIsTurnedOnBesidesWhatTheApplicationReliesOn(): void
    {
        self::assertSame(
            [
                'channel',
                'client',
                'engine',
                'health',
                'http_server',
                'log',
                'prometheus',
                'uni_sse',
                'usage_stats',
                'websocket',
            ],
            $this->sorted(array_keys($this->centrifugo)),
        );
        self::assertSame(
            ['ping_interval', 'proxy', 'user_connection_limit'],
            $this->sorted(array_keys($this->centrifugo['client'])),
        );
        self::assertSame(['connect', 'refresh'], $this->sorted(array_keys($this->centrifugo['client']['proxy'])));
        self::assertSame(['namespaces'], array_keys($this->centrifugo['channel']));
        self::assertSame(['memory'], array_values($this->centrifugo['engine']));
    }

    public function testASubscriberCannotOpenConnectionsWithoutEnd(): void
    {
        self::assertIsInt($this->centrifugo['client']['user_connection_limit']);
        self::assertGreaterThan(0, $this->centrifugo['client']['user_connection_limit']);
    }

    public function testTheApiIsServedOnItsOwnPortOfTheMachineOnly(): void
    {
        $server = $this->centrifugo['http_server'];

        self::assertSame('127.0.0.1', $server['address']);
        self::assertSame('127.0.0.1', $server['internal_address']);
        self::assertNotSame((string) $server['port'], (string) $server['internal_port']);
        self::assertNotSame('', (string) $server['internal_port']);
    }

    /**
     * A page of another site must not open the stream with someone's session cookie: Nginx refuses an Origin
     * that is not the site's own before Centrifugo, in Docker and on a VPS, and lets a request without one
     * through (Portia Desktop). The rule needs its map, declared where Nginx reads the http context.
     *
     * @dataProvider nginxDoors
     */
    public function testNginxTurnsAwayAPageOfAnotherSiteBeforeTheStream(string $mapFile, string $locationFile): void
    {
        $root = dirname(__DIR__, 3);
        $map = (string) file_get_contents($root . '/' . $mapFile);
        $location = (string) file_get_contents($root . '/' . $locationFile);

        self::assertMatchesRegularExpression(
            '/location = \/connection\/uni_sse \{[^}]*limit_except POST \{ deny all; \}[^}]*'
            . 'if \(\$realtime_foreign_origin\) \{ return 403; \}[^}]*proxy_pass/s',
            $location,
        );
        self::assertStringContainsString('map "$http_origin|$http_host" $realtime_foreign_origin {', $map);
        self::assertStringContainsString('    default 1;', $map, 'Anything not recognised is foreign.');
        self::assertStringContainsString('    "~^\|" 0;', $map, 'No Origin: Portia Desktop.');
        self::assertStringContainsString('    "~*^https?://([^/|]+)\|\1$" 0;', $map, 'The Host the browser sent.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function nginxDoors(): iterable
    {
        yield 'docker' => ['docker/nginx.conf', 'docker/nginx.conf'];
        yield 'vps' => ['deploy/realtime/nginx-http.conf', 'deploy/realtime/nginx-location.conf'];
    }

    public function testTheFileHoldsNoSecret(): void
    {
        self::assertArrayNotHasKey('http_api', $this->centrifugo, 'The key comes from the environment.');
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
