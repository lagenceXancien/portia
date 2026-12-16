<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Application;
use PHPUnit\Framework\TestCase;
use Presentation\ServerRequestHandler;
use Psr\Container\ContainerInterface;
use Realtime\Application\RequestingPage;
use ReflectionProperty;
use Realtime\Application\AfterCommitSignal;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use RuntimeException;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

/**
 * Starts the application the way public/index.php, bin/console and the realtime worker do, from the
 * environment alone, and looks at what leaves it.
 */
final class RealtimeApplicationWiringTest extends TestCase
{
    private const KEY = 'k3y-0123456789-0123456789-012345';
    private const API = 'http://centrifugo.internal:3701/api';
    private const STREAM = 'https://app.example.test/connection/uni_sse';

    /** @var list<array{url: string, key: string}> */
    private array $calls = [];

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWithoutTheFlagTheApplicationStartsAndNeverCallsAnEventServer(): void
    {
        $container = $this->application([
            'REALTIME_ENABLED' => 'false',
            'REALTIME_API_URL' => '',
            'REALTIME_API_KEY' => '',
            'REALTIME_STREAM_URL' => '',
        ]);

        self::assertTrue($container->get(AfterCommitSignal::class)->ring($this->channel(), SignalKind::Jobs));
        self::assertSame([], $this->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheRequestHandlerForgetsThePageOnTheInstanceTheChatReads(): void
    {
        $container = $this->application([
            'REALTIME_ENABLED' => 'false',
            'REALTIME_API_URL' => '',
            'REALTIME_API_KEY' => '',
            'REALTIME_STREAM_URL' => '',
        ]);
        $page = $container->get(RequestingPage::class);

        self::assertSame($page, $container->get(RequestingPage::class), 'one instance per process: why it is forgotten');
        $handler = $container->get(ServerRequestHandler::class);
        self::assertSame($page, (new ReflectionProperty($handler, 'page'))->getValue($handler), 'the very instance each request forgets');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTurnedOnWhatAHandlerRingsReachesTheServerApiOfTheEnvironmentWithItsKey(): void
    {
        $container = $this->application([
            'REALTIME_ENABLED' => 'true',
            'REALTIME_API_URL' => self::API,
            'REALTIME_API_KEY' => self::KEY,
            'REALTIME_STREAM_URL' => self::STREAM,
        ]);

        // public/index.php holds, a handler rings, public/index.php settles: one and the same object.
        $container->get(AfterCommitSignal::class)->hold();
        $container->get(AfterCommitSignal::class)->ring($this->channel(), SignalKind::Jobs);
        self::assertSame([], $this->calls);

        $container->get(AfterCommitSignal::class)->settle(200);
        self::assertSame([['url' => self::API . '/publish', 'key' => self::KEY]], $this->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider unsafeEnvironments
     * @param array<string, string> $environment
     */
    public function testTurnedOnTheApplicationRefusesToStartOnAnUnsafeEnvironment(
        array $environment,
        string $reason,
    ): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsafe realtime configuration: ' . $reason);

        $this->environment($environment + [
            'REALTIME_ENABLED' => 'true',
            'REALTIME_API_URL' => self::API,
            'REALTIME_API_KEY' => self::KEY,
            'REALTIME_STREAM_URL' => self::STREAM,
        ]);

        require dirname(__DIR__, 3) . '/bootstrap/container.php';
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function unsafeEnvironments(): iterable
    {
        yield 'a key that can be guessed' => [
            ['REALTIME_API_KEY' => 'short'],
            'REALTIME_API_KEY must hold at least 32 bytes',
        ];
        yield 'the key of the sessions' => [
            ['REALTIME_API_KEY' => self::KEY, 'JWT_TOKEN' => self::KEY],
            'REALTIME_API_KEY must not reuse JWT_TOKEN',
        ];
        yield 'subscribers without encryption' => [
            ['REALTIME_STREAM_URL' => 'http://app.example.test/connection/uni_sse'],
            'REALTIME_STREAM_URL must use https',
        ];
        yield 'no server API' => [
            ['REALTIME_API_URL' => ''],
            'REALTIME_API_URL must be an http(s) URL',
        ];
        yield 'the server API where subscribers connect' => [
            ['REALTIME_API_URL' => 'https://app.example.test/api'],
            'REALTIME_API_URL must be an internal address',
        ];
    }

    /** @param array<string, string> $environment */
    private function application(array $environment): ContainerInterface
    {
        $this->environment($environment);

        $root = dirname(__DIR__, 3);
        $fixtureRoot = sys_get_temp_dir() . '/avatawork-realtime-wiring-' . bin2hex(random_bytes(6));
        mkdir($fixtureRoot . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixtureRoot . '/config/registry/base.json');

        try {
            // The shipped providers and bootstrappers, with the shipped model catalog instead of a
            // developer's encrypted one.
            $container = require $root . '/bootstrap/container.php';
            $container->set(ModelRegistry::class, new ModelRegistry(
                $this->createStub(AssetHelper::class),
                $fixtureRoot,
                new ModelRegistrySecretCipher(InMemoryKeyEncryptionKeyProvider::oneVersion()),
                'test',
            ));
            (new Application($container, true))
                ->addServiceProvider(...$container->get('providers'))
                ->addBootstrapper(...$container->get('bootstrappers'))
                ->boot();
        } finally {
            unlink($fixtureRoot . '/config/registry/base.json');
            rmdir($fixtureRoot . '/config/registry');
            rmdir($fixtureRoot . '/config');
            rmdir($fixtureRoot);
        }

        // Nothing leaves the machine: the calls are caught where the application hands them over.
        $caught = function (string $method, string $url, array $options): MockResponse {
            $key = '';
            foreach ($options['headers'] ?? [] as $header) {
                if (stripos($header, 'X-API-Key:') === 0) {
                    $key = trim(substr($header, strlen('X-API-Key:')));
                }
            }
            $this->calls[] = ['url' => $url, 'key' => $key];

            return new MockResponse('{"result":{}}');
        };
        $container->set(HttpClientInterface::class, new MockHttpClient($caught));

        return $container;
    }

    /**
     * The process environment wins over .env: whatever a developer's file holds, the test decides.
     *
     * @param array<string, string> $environment
     */
    private function environment(array $environment): void
    {
        foreach ($environment as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private function channel(): Channel
    {
        return new Channel(ChannelNamespace::Device, 'pc-42');
    }
}
