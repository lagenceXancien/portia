<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use Application;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Realtime\Application\AfterCommitSignal;
use Realtime\Application\PresenceInterface;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use Realtime\Infrastructure\RealtimeModuleBootstrapper;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Config\ConfigResolver;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Boots the module in a real container and looks at what leaves the application. */
final class RealtimeModuleBootstrapperTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function testOffByDefaultTheApplicationNeverCallsTheEventServer(): void
    {
        $container = $this->boot(['enabled' => false, 'api_url' => '', 'api_key' => '']);

        // Nobody is connected, so nothing is lost: a caller that tries again on "not taken" never loops.
        self::assertTrue($container->get(SignalInterface::class)->ring($this->channel(), SignalKind::Jobs));
        self::assertTrue($container->get(SignalInterface::class)->disconnect(new Subject('device', 'pc-42')));
        self::assertTrue($container->get(AfterCommitSignal::class)->ring($this->channel(), SignalKind::Jobs));
        self::assertTrue($container->get(AfterCommitSignal::class)->disconnect(new Subject('device', 'pc-42')));

        self::assertSame([], $this->calls);
    }

    public function testTurnedOnASignalReachesTheConfiguredServerApi(): void
    {
        $container = $this->boot([
            'enabled' => true,
            'api_url' => 'http://centrifugo:3701/api',
            'api_key' => 'k3y-0123456789-0123456789-012345',
        ]);

        $container->get(SignalInterface::class)->ring($this->channel(), SignalKind::Jobs);

        self::assertSame(['http://centrifugo:3701/api/publish'], $this->calls);
    }

    public function testOffNobodyIsPresentAndTheEventServerIsNeverAsked(): void
    {
        $container = $this->boot(['enabled' => false, 'api_url' => '', 'api_key' => '']);

        self::assertFalse($container->get(PresenceInterface::class)->isPresent($this->channel()));
        self::assertSame([], $this->calls);
    }

    public function testTurnedOnPresenceIsAskedOfTheConfiguredServerApi(): void
    {
        $container = $this->boot([
            'enabled' => true,
            'api_url' => 'http://centrifugo:3701/api',
            'api_key' => 'k3y-0123456789-0123456789-012345',
        ]);

        self::assertTrue($container->get(PresenceInterface::class)->isPresent($this->channel()));
        self::assertSame(['http://centrifugo:3701/api/presence_stats'], $this->calls);
    }

    public function testARequestHandlerAndTheFrontControllerShareTheSameHeldSignals(): void
    {
        $container = $this->boot([
            'enabled' => true,
            'api_url' => 'http://centrifugo:3701/api',
            'api_key' => 'k3y-0123456789-0123456789-012345',
        ]);

        // public/index.php holds, a handler rings, public/index.php settles.
        $container->get(AfterCommitSignal::class)->hold();
        $container->get(AfterCommitSignal::class)->ring($this->channel(), SignalKind::Jobs);
        self::assertSame([], $this->calls);

        $container->get(AfterCommitSignal::class)->committed();
        self::assertSame(['http://centrifugo:3701/api/publish'], $this->calls);
    }

    /** @param array{enabled: bool, api_url: string, api_key: string} $realtime */
    private function boot(array $realtime): Container
    {
        $config = new Config();
        $config->set('realtime', $realtime);

        $container = new Container();
        $container->pushResolver(new ConfigResolver($config));
        $container->set(LoggerInterface::class, new NullLogger());
        $container->set(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url) {
            $this->calls[] = $url;

            return new MockResponse('{"result":{"num_clients":1,"num_users":1}}');
        }));

        // A stand-in for the application: a real one would replace the container the other tests share.
        $application = $this->createMock(Application::class);
        $application->method('set')->willReturnCallback(
            static function (string $abstract, mixed $concrete) use ($container, $application): Application {
                $container->set($abstract, $concrete);

                return $application;
            },
        );
        $container->set(Application::class, $application);
        $container->get(RealtimeModuleBootstrapper::class)->bootstrap();

        return $container;
    }

    private function channel(): Channel
    {
        return new Channel(ChannelNamespace::Device, 'pc-42');
    }
}
