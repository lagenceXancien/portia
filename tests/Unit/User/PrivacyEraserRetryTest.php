<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use User\Infrastructure\Privacy\PrivacyDatabaseEraser;
use User\Infrastructure\Privacy\PrivacyErasureAssetStore;

/** Recette 11/12: an account deletion failed at the first click on MariaDB's 1020 (row changed since last read). */
final class PrivacyEraserRetryTest extends TestCase
{
    public function testARefusedTransactionRunsAgainAndAnotherErrorDoesNot(): void
    {
        $refused = static fn (int $code): DriverException => new DriverException(
            new class ('Record has changed since last read', 'HY000', $code) extends AbstractException {
            },
            null
        );
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static function () use (&$calls, $refused): array {
            if (++$calls === 1) {
                throw $refused(1020);
            }

            return ['done' => 1];
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $eraser = new PrivacyDatabaseEraser($em, new PrivacyErasureAssetStore($connection));
        $run = new \ReflectionMethod($eraser, 'transactional');
        $run->setAccessible(true);

        self::assertSame(['done' => 1], $run->invoke($eraser, static fn (): array => []));
        self::assertSame(2, $calls);

        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willThrowException($refused(1064));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $eraser = new PrivacyDatabaseEraser($em, new PrivacyErasureAssetStore($connection));
        $this->expectException(DriverException::class);
        $run->invoke($eraser, static fn (): array => []);
    }
}
