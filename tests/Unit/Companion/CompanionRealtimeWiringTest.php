<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Application;
use Companion\Infrastructure\CompanionStore;
use Companion\Infrastructure\DeviceAuthenticator;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionDeviceRequestHandler;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\ConnectionProxy;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RecordingSignal;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * Starts the application from the environment the way bin/realtime-worker.php and public/index.php do (shipped
 * providers and bootstrappers), on a database file, and follows a linked computer through it.
 */
final class CompanionRealtimeWiringTest extends TestCase
{
    use CompanionDatabase;

    private const KEY = 'k3y-0123456789-0123456789-012345';
    private const API = 'http://centrifugo.internal:3701/api';

    /** @var list<string> */
    private array $calls = [];

    private string $database = '';

    protected function tearDown(): void
    {
        if ($this->database !== '' && is_file($this->database)) {
            @unlink($this->database);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheWorkerLetsALinkedComputerInOnItsOwnChannel(): void
    {
        [$token, $device] = $this->linkedComputer();
        $container = $this->application();

        $authenticators = iterator_to_array(
            $container->get(ServiceCollectionInterface::class)->ofType(ConnectionAuthenticatorInterface::class)
        );
        self::assertInstanceOf(DeviceAuthenticator::class, $authenticators['device'] ?? null);

        $proxy = $container->get(ConnectionProxy::class);
        $connection = $proxy->connect(new ConnectionAttempt(['Authorization' => ['Bearer ' . $token]]), 1000);
        self::assertNotNull($connection);
        self::assertSame('device:' . $device, $connection->subject->user());
        self::assertSame(['device:' . $device], $connection->channelNames());
        self::assertSame(1000 + ConnectionProxy::TTL, $proxy->refresh('device:' . $device, 1000));
        self::assertNull($proxy->connect(new ConnectionAttempt(['Authorization' => ['Bearer pc_' . str_repeat('0', 64)]]), 1000));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAnActionRingsTheComputerAndUnlinkingCutsItOffThroughTheServerApi(): void
    {
        [, $device, $person, $workspace] = $this->linkedComputer();
        $store = $this->application()->get(CompanionStore::class);
        $row = $store->deviceOf($person, $device);

        $store->enqueue($row, $workspace, $person, 'Chat', 'list_folder', ['path' => 'C:\\']);
        $store->forget($row['id']);

        // Sent at once by the plain signal: nothing is held for the end of a request.
        self::assertSame([self::API . '/publish', self::API . '/disconnect'], $this->calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWithTheEventServerOffInPortiaALinkedComputerIsTurnedAway(): void
    {
        [$token, $device] = $this->linkedComputer();
        $container = $this->application(['REALTIME_ENABLED' => 'false']);

        $authenticator = iterator_to_array(
            $container->get(ServiceCollectionInterface::class)->ofType(ConnectionAuthenticatorInterface::class)
        )['device'];
        $attempt = new ConnectionAttempt(['Authorization' => ['Bearer ' . $token]]);
        self::assertNull($authenticator->authenticate($attempt));
        self::assertFalse($authenticator->mayContinue($device));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testHelloAsBuiltByTheApplicationNamesThePublicStream(): void
    {
        [$token] = $this->linkedComputer();
        $handler = $this->application()->get(CompanionDeviceRequestHandler::class);

        $hello = json_decode((string) $handler->handle($this->hello($token))->getBody(), true);

        self::assertSame(['url' => 'https://app.example.test/connection/uni_sse'], $hello['stream'] ?? null);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testHelloAsBuiltByTheApplicationNamesNoStreamWhenTheEventServerIsOff(): void
    {
        [$token] = $this->linkedComputer();
        $handler = $this->application(['REALTIME_ENABLED' => 'false'])->get(CompanionDeviceRequestHandler::class);

        $hello = json_decode((string) $handler->handle($this->hello($token))->getBody(), true);

        self::assertSame(['device', 'account'], array_keys($hello));
    }

    private function hello(string $token): ServerRequest
    {
        return (new ServerRequest())
            ->withMethod('POST')
            ->withUri(new Uri('https://app.example.test/api/companion/hello'))
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withBody((new StreamFactory())->createStream('{"name":"PC","version":"0.6.0"}'));
    }

    /** @return array{string, string, UserEntity, WorkspaceEntity} the token, the computer's id, its owner, a workspace */
    private function linkedComputer(): array
    {
        $this->database = sys_get_temp_dir() . '/avatawork-companion-wiring-' . bin2hex(random_bytes(6)) . '.sqlite';
        $db = $this->companionDatabase($this->database);
        $person = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->insertPerson($db, $person);
        $store = new CompanionStore($db, new RecordingSignal(), new FakePresence(), new NullLogger());
        $pairing = $store->createPairing('PC', 'windows', '0.6.0');
        $store->decidePairing($pairing['code'], $person, true);
        $claim = $store->claimPairing($pairing['id'], $pairing['secret']);
        $db->close();

        return [$claim['token'], $claim['device']['id'], $person, new WorkspaceEntity($person, new Name('Agence'))];
    }

    /** @param array<string, string> $env overrides of the environment the application starts from */
    private function application(array $env = []): ContainerInterface
    {
        foreach ($env + [
            'REALTIME_ENABLED' => 'true',
            'REALTIME_API_URL' => self::API,
            'REALTIME_API_KEY' => self::KEY,
            'REALTIME_STREAM_URL' => 'https://app.example.test/connection/uni_sse',
            'DB_DRIVER' => 'sqlite',
            'SQLITE_PATH' => $this->database,
        ] as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        $root = dirname(__DIR__, 3);
        $fixtureRoot = sys_get_temp_dir() . '/avatawork-companion-wiring-' . bin2hex(random_bytes(6));
        mkdir($fixtureRoot . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixtureRoot . '/config/registry/base.json');

        try {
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

        $container->set(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->calls[] = $url;

            return new MockResponse('{"result":{}}');
        }));

        return $container;
    }
}
