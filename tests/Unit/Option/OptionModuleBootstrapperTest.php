<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Application;
use Easy\Container\Container;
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
}
