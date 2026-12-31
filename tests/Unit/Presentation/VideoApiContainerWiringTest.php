<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * #723: the source video check reads the model registry, and does nothing when it has none. Every
 * handler test builds VideoApi by hand and passes a registry, so only the real container proves the
 * route gets one. Belongs in tests/Unit/Presentation/. Catches: the parameter typed so the container
 * cannot autowire it (it then injects the `null` default and the check is silently off).
 */
final class VideoApiContainerWiringTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheApplicationContainerGivesTheVideoRouteTheModelRegistry(): void
    {
        [$container, $registry] = $this->applicationContainer();

        $handler = $container->get(VideoApi::class);
        $property = new ReflectionProperty($handler, 'registry');
        $property->setAccessible(true);

        self::assertSame($registry, $property->getValue($handler));
    }

    /** @return array{ContainerInterface,ModelRegistry} */
    private function applicationContainer(): array
    {
        $root = dirname(__DIR__, 3);
        $fixtureRoot = sys_get_temp_dir() . '/avatawork-video-wiring-' . bin2hex(random_bytes(6));
        mkdir($fixtureRoot . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixtureRoot . '/config/registry/base.json');

        try {
            $container = require $root . '/bootstrap/container.php';
            $registry = new ModelRegistry(
                $this->createStub(\Shared\Infrastructure\Helpers\AssetHelper::class),
                $fixtureRoot,
                new \Shared\Infrastructure\Security\ModelRegistrySecretCipher(
                    \Tests\Support\InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                'test',
            );
            $container->set(ModelRegistry::class, $registry);
            $app = new \Application($container, true);
            $app->addServiceProvider(...$container->get('providers'))
                ->addBootstrapper(...$container->get('bootstrappers'))
                ->boot();

            return [$container, $registry];
        } finally {
            unlink($fixtureRoot . '/config/registry/base.json');
            rmdir($fixtureRoot . '/config/registry');
            rmdir($fixtureRoot . '/config');
            rmdir($fixtureRoot);
        }
    }
}
