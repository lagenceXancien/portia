<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Ai\Infrastructure\Services\Kie\Text\MessageService as KieText;
use Ai\Infrastructure\Services\Kie\WebhookRequestHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

/** The real application assembles kie.ai's pieces (06/12). */
final class KieContainerWiringTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheApplicationBuildsEveryKiePiece(): void
    {
        $container = $this->applicationContainer();

        foreach ([VideoService::class, ImageGeneratorService::class, QueueItemSynchronizer::class] as $class) {
            self::assertInstanceOf(KieRelay::class, $this->property($container->get($class), 'kie'), $class);
        }
        self::assertInstanceOf(WebhookRequestHandler::class, $container->get(WebhookRequestHandler::class));
        self::assertInstanceOf(KieText::class, $container->get(KieText::class));

        // No kie.ai key in a fresh install: every turn stays with OpenRouter.
        self::assertFalse($container->get(KieText::class)->supportsModel(new Model('openrouter/anthropic/claude-opus-5.5')));
        $registered = iterator_to_array($container->get(AiServiceFactoryInterface::class)->list(MessageServiceInterface::class), false);
        self::assertNotEmpty(array_filter($registered, fn ($s) => $s instanceof KieText), 'kie.ai is asked before OpenRouter');
    }

    private function applicationContainer(): ContainerInterface
    {
        $root = dirname(__DIR__, 3);
        $fixtureRoot = sys_get_temp_dir() . '/avatawork-kie-wiring-' . bin2hex(random_bytes(6));
        mkdir($fixtureRoot . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixtureRoot . '/config/registry/base.json');

        try {
            $container = require $root . '/bootstrap/container.php';
            $registry = new \Shared\Infrastructure\Services\ModelRegistry(
                $this->createStub(\Shared\Infrastructure\Helpers\AssetHelper::class),
                $fixtureRoot,
                new \Shared\Infrastructure\Security\ModelRegistrySecretCipher(
                    \Tests\Support\InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                'test',
            );
            $container->set(\Shared\Infrastructure\Services\ModelRegistry::class, $registry);
            $app = new \Application($container, true);
            $app->addServiceProvider(...$container->get('providers'))
                ->addBootstrapper(...$container->get('bootstrappers'))
                ->boot();

            return $container;
        } finally {
            unlink($fixtureRoot . '/config/registry/base.json');
            rmdir($fixtureRoot . '/config/registry');
            rmdir($fixtureRoot . '/config');
            rmdir($fixtureRoot);
        }
    }

    private function property(object $object, string $property): mixed
    {
        $reflection = new ReflectionProperty($object, $property);

        return $reflection->getValue($object);
    }
}
