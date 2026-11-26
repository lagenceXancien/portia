<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

/**
 * #238 through the real ModelRegistry, the catalogue the Studio is built from.
 * Only Pika 2.2 left fal.ai; Veo 3.1 Lite is still live (checked on fal.ai, 26/11).
 */
final class RetiredPikaRegistryTest extends TestCase
{
    private const RETIRED = ['fal-ai/pika/v2.2'];

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            $this->remove($root);
        }
    }

    public function testTheStudioCatalogueNoLongerOffersPikaButKeepsEveryVeo31Tier(): void
    {
        $keys = $this->keys($this->load($this->base()));

        foreach (self::RETIRED as $key) {
            self::assertArrayNotHasKey($key, $keys);
        }
        self::assertArrayHasKey('fal-ai/veo3.1/fast', $keys);
        self::assertArrayHasKey('fal-ai/veo3.1', $keys);
        self::assertArrayHasKey('fal-ai/veo3.1/lite', $keys);
    }

    public function testACatalogueStillCarryingTheCardsDoesNotOfferThem(): void
    {
        // An older base.json, or an import, that still has the Pika card.
        $base = $this->base();
        foreach ($base['directory'] as &$service) {
            if (in_array('fal-ai/veo3.1/fast', array_column($service['models'], 'key'), true)) {
                $service['models'][] = $this->card('fal-ai/pika/v2.2', '/fal-ai/pika/v2.2/text-to-video');
            }
        }
        unset($service);

        $keys = $this->keys($this->load($base));

        foreach (self::RETIRED as $key) {
            self::assertArrayNotHasKey($key, $keys);
        }
        self::assertArrayHasKey('fal-ai/veo3.1/fast', $keys);
    }

    private function base(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function card(string $key, string $endpoint): array
    {
        return [
            'type' => 'video',
            'key' => $key,
            'name' => $key,
            'rates' => [],
            'config' => ['endpoint' => $endpoint, 'params' => []],
        ];
    }

    private function load(array $base, ?array $stored = null): ModelRegistry
    {
        $root = sys_get_temp_dir() . '/avatawork-retired-238-' . bin2hex(random_bytes(6));
        $this->roots[] = $root;
        mkdir($root . '/config/registry', 0777, true);
        file_put_contents($root . '/config/registry/base.json', json_encode($base, JSON_UNESCAPED_SLASHES));
        if ($stored !== null) {
            mkdir($root . '/var/registry', 0777, true);
            file_put_contents($root . '/' . ModelRegistry::STORED, json_encode($stored, JSON_UNESCAPED_SLASHES));
        }

        return new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $root,
            new ModelRegistrySecretCipher(InMemoryKeyEncryptionKeyProvider::oneVersion()),
        );
    }

    /** @return array<string,array> */
    private function keys(ModelRegistry $registry): array
    {
        $cards = [];
        foreach ($registry['directory'] as $service) {
            foreach ($service['models'] as $model) {
                $cards[$model['key']] = $model;
            }
        }

        return $cards;
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
