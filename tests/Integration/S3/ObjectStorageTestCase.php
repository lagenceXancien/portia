<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use Aws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * Base of the object storage integration tests (US-075). Each test works
 * under its own key prefix and removes what it wrote; database rows are
 * rolled back.
 */
abstract class ObjectStorageTestCase extends TestCase
{
    private static ?ContainerInterface $container = null;

    /** @var list<string> Keys written under the uploads prefix. */
    private array $written = [];

    private ?EntityManagerInterface $entityManager = null;

    protected string $prefix = '';

    public static function useContainer(ContainerInterface $container): void
    {
        self::$container = $container;
    }

    protected function setUp(): void
    {
        self::assertTrue(
            $this->configuration()->usesObjectStorage(),
            'The suite runs with STORAGE_DRIVER=s3 only.',
        );

        $this->prefix = 'it-' . bin2hex(random_bytes(6));
        $this->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $cdn = $this->cdn();
        foreach ($this->written as $key) {
            if ($cdn->fileExists($key)) {
                $cdn->delete($key);
            }
        }

        $connection = $this->connection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $this->entityManager = null;
    }

    /** Writes a file through the application and remembers it for cleanup. */
    protected function store(string $name, string $contents): string
    {
        $key = $this->prefix . '/' . $name;
        $this->cdn()->write($key, $contents);
        $this->written[] = $key;

        return $key;
    }

    protected function forget(string $key): void
    {
        $this->written[] = $key;
    }

    /** @return array{status: int, body: string, headers: array<string, list<string>>} */
    protected function fetch(string $url): array
    {
        $response = (new Client())->request('GET', $url, [
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 10,
        ]);

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getBody(),
            'headers' => array_change_key_case($response->getHeaders()),
        ];
    }

    protected function cdn(): CdnInterface
    {
        return $this->service(CdnInterface::class);
    }

    protected function configuration(): ObjectStorageConfiguration
    {
        return $this->service(ObjectStorageConfiguration::class);
    }

    protected function client(): S3Client
    {
        return (new S3ClientFactory())->internal($this->configuration());
    }

    protected function connection(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }

    protected function entityManager(): EntityManagerInterface
    {
        if ($this->entityManager === null) {
            $application = $this->service(EntityManagerInterface::class);
            $this->entityManager = new EntityManager(
                $application->getConnection(),
                $application->getConfiguration(),
                $application->getEventManager(),
            );
        }

        return $this->entityManager;
    }

    /**
     * @template T of object
     * @param class-string<T> $identifier
     * @return T
     */
    protected function service(string $identifier): object
    {
        if (self::$container === null) {
            throw new LogicException('Run this suite with phpunit.s3.xml.');
        }

        return self::$container->get($identifier);
    }
}
