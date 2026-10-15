<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Health\LivenessRequestHandler;
use Presentation\RequestHandlers\Health\ReadinessRequestHandler;
use Presentation\RequestHandlers\Health\VersionRequestHandler;
use Psr\Http\Message\ResponseInterface;

final class HealthRequestHandlersTest extends TestCase
{
    private string $writableDirectory;

    protected function setUp(): void
    {
        $this->writableDirectory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'avatawork-health-'
            . bin2hex(random_bytes(8));
        mkdir($this->writableDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->writableDirectory)) {
            foreach (glob($this->writableDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->writableDirectory);
        }
    }

    public function testLivenessHasNoExternalDependency(): void
    {
        $response = (new LivenessRequestHandler())->handle(
            ServerRequestFactory::fromGlobals()
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(
            ['status' => 'alive'],
            json_decode((string) $response->getBody(), true)
        );
    }

    public function testReadinessRequiresDatabaseAndPrivateStorage(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with('SELECT 1')
            ->willReturn(1);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $response = (new ReadinessRequestHandler(
            $entityManager,
            $this->writableDirectory,
            $this->writableDirectory
        ))->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ready', $this->payload($response)['status']);
    }

    /** 04/10: a metadata cache with « id_id » columns failed every page while /health/ready said « ready ». */
    public function testReadinessFailsWhenTheMappingCannotReadARow(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getRepository')->willThrowException(
            new \RuntimeException('Could not resolve type of column "id" of class "Billing\Domain\Entities\PlanEntity"'),
        );

        $response = (new ReadinessRequestHandler($entityManager, $this->writableDirectory, $this->writableDirectory))
            ->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(503, $response->getStatusCode());
        self::assertFalse($this->payload($response)['checks']['doctrine_mapping']);
    }

    public function testReadinessFailsClosedWithoutARequiredDirectory(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $response = (new ReadinessRequestHandler(
            $entityManager,
            $this->writableDirectory,
            $this->writableDirectory . '-missing'
        ))->handle(ServerRequestFactory::fromGlobals());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('10', $response->getHeaderLine('Retry-After'));
        self::assertFalse($this->payload($response)['checks']['private_embeddings']);
    }

    public function testRemoteAssetsRequireARecentSuccessfulLumaSweep(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $heartbeat = new LumaSweeperHeartbeat($this->writableDirectory);
        $handler = new ReadinessRequestHandler(
            $entityManager,
            $this->writableDirectory,
            $this->writableDirectory,
            $heartbeat,
            true,
            true,
            7_200,
        );

        $notReady = $handler->handle(ServerRequestFactory::fromGlobals());
        self::assertSame(503, $notReady->getStatusCode());
        self::assertFalse(
            $this->payload($notReady)['checks']['luma_input_sweeper']
        );

        self::assertTrue($heartbeat->recordSuccess(0));
        $ready = $handler->handle(ServerRequestFactory::fromGlobals());
        self::assertSame(200, $ready->getStatusCode());
        self::assertTrue(
            $this->payload($ready)['checks']['luma_input_sweeper']
        );
    }

    public function testVersionResponseContainsNoConfiguration(): void
    {
        $response = (new VersionRequestHandler(
            '4.1.1',
            str_repeat('a', 40)
        ))->handle(ServerRequestFactory::fromGlobals());

        self::assertSame([
            'product' => 'Avatawork',
            'version' => '4.1.1',
            'sha' => str_repeat('a', 40),
        ], $this->payload($response));
    }

    /** @return array<string, mixed> */
    private function payload(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }
}
