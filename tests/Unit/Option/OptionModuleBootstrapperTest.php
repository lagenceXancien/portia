<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Application;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Easy\Container\Container;
use Exception;
use Option\Infrastructure\Security\OptionStorageException;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Infrastructure\OptionModuleBootstrapper;
use Option\Infrastructure\OptionResolver;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use PHPUnit\Framework\TestCase;

final class OptionModuleBootstrapperTest extends TestCase
{
    public function testProductionBootPerformsStrictStorageVerification(): void
    {
        $application = $this->createMock(Application::class);
        $application
            ->expects(self::once())
            ->method('set')
            ->with(OptionRepositoryInterface::class, OptionRepository::class)
            ->willReturnSelf();
        $container = $this->createMock(Container::class);
        $container
            ->expects(self::once())
            ->method('pushResolver')
            ->willReturnSelf();
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->expects(self::once())->method('verifyStorage');

        (new OptionModuleBootstrapper(
            $application,
            $container,
            $resolver,
            'prod',
        ))->bootstrap();
    }

    public function testProductionBootToleratesANotYetMigratedOptionTable(): void
    {
        $driverException = new class ('Table option does not exist') extends Exception implements DriverExceptionInterface {
            public function getSQLState(): ?string
            {
                return '42S02';
            }
        };
        $resolver = $this->createMock(OptionResolver::class);
        $resolver
            ->expects(self::once())
            ->method('verifyStorage')
            ->willThrowException(new TableNotFoundException($driverException, null));

        (new OptionModuleBootstrapper(
            $this->createStub(Application::class),
            $this->createStub(Container::class),
            $resolver,
            'prod',
        ))->bootstrap();

        // Reaching this point without an exception is the assertion: a fresh
        // database must be able to boot the console that runs the migrations.
        $this->addToAssertionCount(1);
    }

    public function testProductionBootStillFailsOnTamperedStorage(): void
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver
            ->method('verifyStorage')
            ->willThrowException(new OptionStorageException('The option storage record is invalid.'));

        $this->expectException(OptionStorageException::class);

        (new OptionModuleBootstrapper(
            $this->createStub(Application::class),
            $this->createStub(Container::class),
            $resolver,
            'prod',
        ))->bootstrap();
    }
}
