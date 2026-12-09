<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Option\Application\Commands\SaveOptionCommand;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelCatalog;
use Shared\Infrastructure\Services\ModelCatalogCards;
use Shared\Infrastructure\Services\ModelCatalogPrices;
use Shared\Infrastructure\Services\ModelCatalogReader;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

/** Each provider's list, and what adding a model from it does (06/12). */
final class ModelCatalogTest extends TestCase
{
    private string $root;
    private array $saved = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/avatawork-catalog-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config/registry', 0700, true);
        mkdir($this->root . '/cache', 0700, true);
        file_put_contents($this->root . '/config/registry/base.json', json_encode(['directory' => [
            ['key' => 'or', 'name' => 'OpenRouter', 'custom' => true, 'server' => 'https://openrouter.ai/api/v1', 'allowed_custom_types' => ['llm'], 'models' => [
                ['type' => 'llm', 'key' => 'openrouter/acme/known', 'name' => 'Known', 'enabled' => true],
            ]],
            ['key' => 'falai', 'name' => 'Fal AI', 'models' => [
                ['type' => 'video', 'key' => 'fal-ai/veo3.1', 'name' => 'Veo 3.1', 'enabled' => false, 'config' => ['endpoint' => '/fal-ai/veo3.1/text-to-video', 'modes' => ['i2v' => '/fal-ai/veo3.1/image-to-video']]],
            ]],
            ['key' => 'kie', 'name' => 'Kie', 'models' => [
                ['type' => 'video', 'key' => 'kie/old', 'name' => 'Old', 'enabled' => false],
            ]],
            ['key' => 'empty', 'name' => 'Nothing', 'models' => []],
        ]]));
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    public function testOpenRouterListsWhatCanBeAdded(): void
    {
        $list = $this->catalog()->list('or');
        $byId = array_column($list['models'], null, 'id');

        self::assertSame('active', $byId['acme/known']['state']);
        self::assertSame('addable', $byId['acme/new-text']['state']);
        self::assertSame('unsupported', $byId['acme/painter']['state'], 'Portia does not make images through OpenRouter');
        self::assertSame(0.5, $byId['acme/new-text']['input'], 'dollars per million tokens');
        self::assertSame('Acme', $byId['acme/new-text']['author']);
        self::assertNotContains('empty', array_column($this->catalog()->providers(), 'key'), 'a provider with no model is left out');
    }

    public function testAnAddedTextModelWorksAndIsPricedInCredits(): void
    {
        $result = $this->catalog(creditsPerUsd: 1000)->add('or', 'acme/new-text');

        self::assertTrue($result['priced']);
        self::assertSame('openrouter/acme/new-text', $result['model']['key']);
        self::assertTrue($result['model']['enabled']);
        self::assertSame(['text', 'image'], $result['model']['modalities']['input']);
        $rates = json_decode($this->saved['credit_rate'], true);
        // 0.5 $ per million tokens × 1000 credits per dollar.
        self::assertSame('0.0005', $rates['openrouter/acme/new-text-input']);
        self::assertSame('0.002', $rates['openrouter/acme/new-text-output']);
        self::assertSame('7', $rates['already'], 'other prices are kept');

        $stored = new ModelRegistry($this->createStub(AssetHelper::class), $this->root, $this->cipher(), 'test');
        $keys = array_column($stored['directory'][0]['models'], 'key');
        self::assertContains('openrouter/acme/new-text', $keys, 'the registry keeps it');
    }

    public function testWithoutACreditPriceTheModelWaitsForOne(): void
    {
        $result = $this->catalog()->add('or', 'acme/new-text');

        self::assertFalse($result['priced']);
        self::assertArrayNotHasKey('credit_rate', $this->saved);
    }

    public function testFalModelsAreMatchedByTheEndpointsTheirCardCalls(): void
    {
        $byId = array_column($this->catalog()->list('falai')['models'], null, 'id');

        self::assertSame('inactive', $byId['fal-ai/veo3.1/image-to-video']['state']);
        self::assertSame('fal-ai/veo3.1', $byId['fal-ai/veo3.1/image-to-video']['key']);
        self::assertSame('video', $byId['fal-ai/veo3.1/image-to-video']['type']);
        self::assertSame('unsupported', $byId['fal-ai/unknown-video']['state']);
    }

    public function testAddingAKnownFalModelTurnsItsCardOn(): void
    {
        $catalog = $this->catalog();
        self::assertTrue($catalog->add('falai', 'fal-ai/veo3.1/image-to-video')['model']['enabled']);

        $this->expectException(\Shared\Infrastructure\Services\ModelCatalogException::class);
        $catalog->add('falai', 'fal-ai/unknown-video');
    }

    public function testAProviderWithoutACatalogShowsTheModelsPortiaKnows(): void
    {
        file_put_contents($this->root . '/config/registry/import.json', json_encode(['directory' => [
            ['key' => 'kie', 'name' => 'Kie', 'models' => [['type' => 'video', 'key' => 'kie/veo', 'name' => 'Veo by Kie']]],
        ]]));
        $catalog = $this->catalog();

        $kie = array_column($catalog->providers(), null, 'key')['kie'];
        self::assertFalse($kie['catalog']);
        self::assertTrue($kie['ready']);

        $byId = array_column($catalog->list('kie')['models'], null, 'id');
        self::assertSame('inactive', $byId['kie/old']['state']);
        self::assertSame('addable', $byId['kie/veo']['state'], 'a card Portia ships');

        self::assertTrue($catalog->add('kie', 'kie/veo')['model']['enabled']);
        self::assertTrue($catalog->add('kie', 'kie/old')['model']['enabled']);
        $this->expectException(\Shared\Infrastructure\Services\ModelCatalogException::class);
        $catalog->add('kie', 'kie/unknown');
    }

    public function testTheCatalogIsReadOnceADay(): void
    {
        $calls = 0;
        $this->catalog(calls: $calls)->list('or');
        $this->catalog(calls: $calls)->list('or');
        self::assertSame(1, $calls);

        $catalog = $this->catalog(calls: $calls);
        $catalog->refresh('or');
        $catalog->list('or');
        self::assertSame(2, $calls);
    }

    private function catalog(?float $creditsPerUsd = null, int &$calls = 0): ModelCatalog
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$calls) {
            $calls++;
            $body = str_contains((string) $request->getUri(), 'fal.ai')
                ? ['models' => [
                    ['endpoint_id' => 'fal-ai/veo3.1/image-to-video', 'metadata' => ['display_name' => 'Veo 3.1', 'category' => 'image-to-video']],
                    ['endpoint_id' => 'fal-ai/unknown-video', 'metadata' => ['display_name' => 'Unknown', 'category' => 'text-to-video']],
                ], 'has_more' => false]
                : ['data' => [
                    ['id' => 'acme/known', 'name' => 'Acme: Known', 'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'], 'architecture' => ['output_modalities' => ['text']]],
                    ['id' => 'acme/new-text', 'name' => 'Acme: New text', 'context_length' => 128000, 'supported_parameters' => ['tools'], 'pricing' => ['prompt' => '0.0000005', 'completion' => '0.000002'], 'architecture' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text']]],
                    ['id' => 'acme/painter', 'name' => 'Acme: Painter', 'pricing' => [], 'architecture' => ['output_modalities' => ['image']]],
                ]];
            $response = new Response('php://memory', 200);
            $response->getBody()->write(json_encode($body));
            $response->getBody()->rewind();

            return $response;
        });

        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (SaveOptionCommand $cmd) {
            $this->saved[$cmd->key->value] = $cmd->value->value;
            return null;
        });

        $registry = new ModelRegistry($this->createStub(AssetHelper::class), $this->root, $this->cipher(), 'test');

        return new ModelCatalog(
            $registry,
            new ModelCatalogCards($registry),
            new ModelCatalogReader($client, new RequestFactory(), $this->root . '/cache', falKey: 'fal'),
            new ModelCatalogPrices($dispatcher, ['already' => '7'], $creditsPerUsd),
        );
    }

    private function cipher(): ModelRegistrySecretCipher
    {
        return new ModelRegistrySecretCipher(InMemoryKeyEncryptionKeyProvider::oneVersion());
    }
}
