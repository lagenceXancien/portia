<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Admin\Api\Models\AddFromCatalogApi;
use Presentation\RequestHandlers\Admin\Api\Models\CatalogApi;
use Presentation\RequestHandlers\Admin\Api\Models\SaveCatalogCreditsApi;
use Shared\Infrastructure\Services\ModelCatalog;

/** The real application builds the catalog and its three routes (06/12). */
final class ModelCatalogWiringTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheApplicationBuildsTheCatalog(): void
    {
        $root = dirname(__DIR__, 3);
        $fixture = sys_get_temp_dir() . '/avatawork-catalog-wiring-' . bin2hex(random_bytes(6));
        mkdir($fixture . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixture . '/config/registry/base.json');

        try {
            $container = require $root . '/bootstrap/container.php';
            $container->set(\Shared\Infrastructure\Services\ModelRegistry::class, new \Shared\Infrastructure\Services\ModelRegistry(
                $this->createStub(\Shared\Infrastructure\Helpers\AssetHelper::class),
                $fixture,
                new \Shared\Infrastructure\Security\ModelRegistrySecretCipher(\Tests\Support\InMemoryKeyEncryptionKeyProvider::oneVersion()),
                'test',
            ));
            $app = new \Application($container, true);
            $app->addServiceProvider(...$container->get('providers'))
                ->addBootstrapper(...$container->get('bootstrappers'))
                ->boot();

            foreach ([ModelCatalog::class, CatalogApi::class, AddFromCatalogApi::class, SaveCatalogCreditsApi::class] as $class) {
                self::assertInstanceOf($class, $container->get($class));
            }
            $providers = array_column($container->get(ModelCatalog::class)->providers(), 'key');
            self::assertContains('falai', $providers);
            self::assertContains('anthropic', $providers);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($fixture);
        }
    }
}
