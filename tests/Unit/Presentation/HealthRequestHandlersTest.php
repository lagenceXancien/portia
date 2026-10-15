<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\CdnInterface;
use RuntimeException;
use Psr\SimpleCache\CacheInterface;
use Presentation\RequestHandlers\Health\ConfigurationProbe;
use Presentation\RequestHandlers\Health\HealthRequestHandler;
use Presentation\RequestHandlers\Health\LivenessRequestHandler;
use Presentation\RequestHandlers\Health\ReadinessRequestHandler;
use Presentation\RequestHandlers\Health\StorageProbe;
use Presentation\RequestHandlers\Health\VersionRequestHandler;
use Psr\Http\Message\ResponseInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

final class HealthRequestHandlersTest extends TestCase
{
    private const KEYRING = '{"1":"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="}';

    private string $writableDirectory;

    /** @var array<string, string|null> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->writableDirectory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'avatawork-health-'
            . bin2hex(random_bytes(8));
        mkdir($this->writableDirectory, 0700, true);

        foreach (['JWT_TOKEN', 'AUDIT_LOG_HMAC_KEYS', 'AUDIT_LOG_HMAC_CURRENT_VERSION'] as $name) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
        }
        $_ENV['JWT_TOKEN'] = str_repeat('k', 32);
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = self::KEYRING;
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->writableDirectory)) {
            foreach (glob($this->writableDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->writableDirectory);
        }
        foreach ($this->previousEnv as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testLivenessHasNoExternalDependency(): void
    {
        $response = (new LivenessRequestHandler())->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['status' => 'alive'], $this->payload($response));
    }

    public function testReadinessRequiresDatabaseStorageAndConfiguration(): void
    {
        $response = $this->readiness($this->entityManager(true))->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->payload($response);
        self::assertSame('ready', $payload['status']);
        self::assertSame(
            [
                'database' => true,
                'configuration' => true,
                'private_uploads' => true,
                'private_embeddings' => true,
                'cache' => true,
                'public_uploads' => true,
            ],
            $payload['checks'],
        );
    }

    public function testReadinessFailsClosedWithoutARequiredDirectory(): void
    {
        $storage = new StorageProbe(
            $this->writableDirectory,
            $this->writableDirectory . '/missing',
            $this->writableDirectory,
            $this->writableDirectory,
        );

        $response = $this->readiness($this->entityManager(true), $storage)->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('10', $response->getHeaderLine('Retry-After'));
        self::assertFalse($this->payload($response)['checks']['private_embeddings']);
    }

    public function testReadinessFailsClosedWhenTheDatabaseIsUnreachable(): void
    {
        $response = $this->readiness($this->entityManager(false))->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertFalse($this->payload($response)['checks']['database']);
    }

    /**
     * @dataProvider incompleteConfigurations
     */
    public function testReadinessReportsMissingSecretsAsABooleanOnly(callable $break): void
    {
        $configuration = $break();

        $response = $this->readiness($this->entityManager(true), null, $configuration)->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(503, $response->getStatusCode());
        $payload = $this->payload($response);
        self::assertFalse($payload['checks']['configuration']);
        self::assertStringNotContainsString('AAAA', (string) $response->getBody(), 'no key material leaks');
        self::assertStringNotContainsString(str_repeat('k', 32), (string) $response->getBody());
    }

    /**
     * @return iterable<string, array{callable(): ConfigurationProbe}>
     */
    public static function incompleteConfigurations(): iterable
    {
        yield 'no BYOK keyring version' => [
            static fn (): ConfigurationProbe => new ConfigurationProbe(0, self::KEYRING)
        ];
        yield 'empty BYOK keyring' => [static fn (): ConfigurationProbe => new ConfigurationProbe(1, '{}')];
        yield 'no audit keyring' => [static function (): ConfigurationProbe {
            $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '0';

            return new ConfigurationProbe(1, self::KEYRING);
        }];
        yield 'no session key' => [static function (): ConfigurationProbe {
            $_ENV['JWT_TOKEN'] = '';

            return new ConfigurationProbe(1, self::KEYRING);
        }];
    }

    public function testRemoteAssetsRequireARecentSuccessfulLumaSweep(): void
    {
        $heartbeat = new LumaSweeperHeartbeat($this->writableDirectory);
        $handler = new ReadinessRequestHandler(
            $this->entityManager(true),
            $this->storage(),
            new ConfigurationProbe(1, self::KEYRING),
            $heartbeat,
            true,
            true,
            3_600,
        );

        $notReady = $handler->handle(ServerRequestFactory::fromGlobals());
        self::assertSame(503, $notReady->getStatusCode());
        self::assertFalse($this->payload($notReady)['checks']['luma_input_sweeper']);

        self::assertTrue($heartbeat->recordSuccess(0));
        $ready = $handler->handle(ServerRequestFactory::fromGlobals());
        self::assertSame(200, $ready->getStatusCode());
        self::assertTrue($this->payload($ready)['checks']['luma_input_sweeper']);
    }

    /**
     * C2-20: the probes run once every few seconds, whatever the number of
     * health requests. Before this correction every request cost one SQL
     * query and one storage request.
     */
    public function testTheProbesRunOnceWithinTheCacheWindow(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')->with('SELECT 1')->willReturn(1);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $cache = new Psr16Cache(new ArrayAdapter());
        $handler = new ReadinessRequestHandler(
            $entityManager,
            $this->storage(),
            new ConfigurationProbe(1, self::KEYRING),
            cache: $cache,
        );

        $first = $handler->handle(ServerRequestFactory::fromGlobals());
        $second = $handler->handle(ServerRequestFactory::fromGlobals());
        $summary = (new HealthRequestHandler($handler))->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(200, $first->getStatusCode());
        self::assertSame($this->payload($first)['checks'], $this->payload($second)['checks']);
        self::assertSame(200, $summary->getStatusCode());
        self::assertSame('no-store', $second->getHeaderLine('Cache-Control'), 'the HTTP answer itself is not cached');
    }

    public function testACacheFailureOnlyCostsTheProbe(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willThrowException(new RuntimeException('cache down'));
        $cache->method('set')->willThrowException(new RuntimeException('cache down'));

        $response = (new ReadinessRequestHandler(
            $this->entityManager(true),
            $this->storage(),
            new ConfigurationProbe(1, self::KEYRING),
            cache: $cache,
        ))->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(200, $response->getStatusCode());
    }

    /** C2-20: with object storage the witness lives in the bucket, shared by every instance. */
    public function testTheLumaWitnessIsSharedThroughTheObjectStorage(): void
    {
        $objects = [];
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('write')->willReturnCallback(
            static function (string $path, string $contents) use (&$objects): void {
                $objects[$path] = $contents;
            },
        );
        $cdn->method('fileExists')->willReturnCallback(static function (string $path) use (&$objects): bool {
            return isset($objects[$path]);
        });
        $cdn->method('read')->willReturnCallback(static function (string $path) use (&$objects): string {
            return $objects[$path];
        });
        $storage = new ObjectStorageConfiguration([
            'driver' => 's3',
            's3' => [
                'bucket' => 'avatawork',
                'region' => 'fr-par',
                'endpoint' => 'https://s3.example.test',
                'access_key_id' => 'k',
                'secret_access_key' => 's',
                'server_side_encryption' => 'AES256',
            ],
        ]);
        $writer = new LumaSweeperHeartbeat($this->writableDirectory, $cdn, $storage);
        $otherInstance = new LumaSweeperHeartbeat('/nonexistent/private', $cdn, $storage);

        self::assertFalse($otherInstance->isFresh(3_600));
        self::assertTrue($writer->recordSuccess(3));

        self::assertTrue($otherInstance->isFresh(3_600), 'another instance reads the witness from the bucket');
        self::assertSame(['.storage-check/luma-input-sweeper-heartbeat.json'], array_keys($objects));
        self::assertFileDoesNotExist($this->writableDirectory . '/luma-input-sweeper-heartbeat.json');
    }

    public function testHealthSummaryAggregatesLivenessAndReadiness(): void
    {
        $healthy = (new HealthRequestHandler($this->readiness($this->entityManager(true))))
            ->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(200, $healthy->getStatusCode());
        self::assertSame('healthy', $this->payload($healthy)['status']);
        self::assertTrue($this->payload($healthy)['checks']['live']);
        self::assertTrue($this->payload($healthy)['checks']['database']);

        $degraded = (new HealthRequestHandler($this->readiness($this->entityManager(false))))
            ->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(503, $degraded->getStatusCode());
        self::assertSame('degraded', $this->payload($degraded)['status']);
        self::assertSame('10', $degraded->getHeaderLine('Retry-After'));
        self::assertDoesNotMatchRegularExpression(
            '/\d+\.\d+\.\d+|\/home\/|\/var\/|localhost|Exception/',
            (string) $degraded->getBody(),
            'no version, path, host or raw error in the health payload',
        );
    }

    public function testVersionIsHiddenFromAnonymousAndNonAdminCallers(): void
    {
        $handler = new VersionRequestHandler('4.1.1', str_repeat('a', 40));

        $anonymous = $handler->handle(ServerRequestFactory::fromGlobals());
        self::assertSame(404, $anonymous->getStatusCode());
        self::assertStringNotContainsString('4.1.1', (string) $anonymous->getBody());

        $member = $this->user(Role::USER, Status::ACTIVE);
        $asMember = $handler->handle(
            ServerRequestFactory::fromGlobals()->withAttribute(UserEntity::class, $member)
        );
        self::assertSame(404, $asMember->getStatusCode());

        $inactiveAdmin = $this->user(Role::ADMIN, Status::INACTIVE);
        $asInactiveAdmin = $handler->handle(
            ServerRequestFactory::fromGlobals()->withAttribute(UserEntity::class, $inactiveAdmin)
        );
        self::assertSame(404, $asInactiveAdmin->getStatusCode());
    }

    public function testVersionIsAvailableToActiveAdministrators(): void
    {
        $response = (new VersionRequestHandler('4.1.1', str_repeat('a', 40)))->handle(
            ServerRequestFactory::fromGlobals()
                ->withAttribute(UserEntity::class, $this->user(Role::ADMIN, Status::ACTIVE))
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'product' => 'Avatawork',
            'version' => '4.1.1',
            'sha' => str_repeat('a', 40),
        ], $this->payload($response));
    }

    private function readiness(
        EntityManagerInterface $entityManager,
        ?StorageProbe $storage = null,
        ?ConfigurationProbe $configuration = null,
    ): ReadinessRequestHandler {
        return new ReadinessRequestHandler(
            $entityManager,
            $storage ?? $this->storage(),
            $configuration ?? new ConfigurationProbe(1, self::KEYRING),
        );
    }

    private function storage(): StorageProbe
    {
        return new StorageProbe(
            $this->writableDirectory,
            $this->writableDirectory,
            $this->writableDirectory,
            $this->writableDirectory,
        );
    }

    private function entityManager(bool $reachable): EntityManagerInterface
    {
        $connection = $this->createMock(Connection::class);
        if ($reachable) {
            $connection->method('fetchOne')->with('SELECT 1')->willReturn(1);
        } else {
            $connection->method('fetchOne')->willThrowException(new \RuntimeException('connection refused'));
        }
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return $entityManager;
    }

    private function user(Role $role, Status $status): UserEntity
    {
        $user = new UserEntity(
            new Email('ops@example.test'),
            new FirstName('Ops'),
            new LastName('User'),
        );
        $user->setRole($role);
        $user->setStatus($status);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
