<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class ModelRegistryAtRestEncryptionTest extends TestCase
{
    private string $root;
    private ModelRegistrySecretCipher $cipher;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir()
            . '/avatawork-registry-cipher-'
            . bin2hex(random_bytes(6));
        mkdir($this->root . '/config/registry', 0700, true);
        file_put_contents(
            $this->root . '/config/registry/base.json',
            json_encode(['directory' => []], JSON_THROW_ON_ERROR),
        );
        $this->cipher = new ModelRegistrySecretCipher(
            InMemoryKeyEncryptionKeyProvider::oneVersion(),
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/config/registry/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root . '/config/registry');
        @rmdir($this->root . '/config');
        @rmdir($this->root);
    }

    public function testItEncryptsConfiguredRegistrySecretsAtRest(): void
    {
        $this->writePlaintextRegistry();
        $registry = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $this->root,
            $this->cipher,
            'dev',
        );

        $registry->save();

        $stored = (string) file_get_contents($this->registryPath());
        self::assertStringNotContainsString('registry-secret', $stored);
        self::assertStringNotContainsString('header-secret', $stored);
        self::assertStringContainsString(ModelRegistrySecretCipher::FORMAT, $stored);

        $reloaded = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $this->root,
            $this->cipher,
            'prod',
        );
        self::assertSame(
            'registry-secret',
            $reloaded['directory'][0]['api_key'] ?? null,
        );
    }

    public function testProductionRejectsPlaintextRegistrySecrets(): void
    {
        $this->writePlaintextRegistry();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plaintext model registry secrets');
        (new ModelRegistryStorageGuard())->assertSafe(
            $this->root,
            'prod',
            false,
        );
    }

    public function testTamperedEnvelopeFailsAuthentication(): void
    {
        $this->writePlaintextRegistry();
        $registry = new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $this->root,
            $this->cipher,
            'dev',
        );
        $registry->save();

        $stored = json_decode(
            (string) file_get_contents($this->registryPath()),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $stored['ciphertext'][5] = $stored['ciphertext'][5] === 'A' ? 'B' : 'A';
        file_put_contents(
            $this->registryPath(),
            json_encode($stored, JSON_THROW_ON_ERROR),
        );

        $this->expectException(RuntimeException::class);
        new ModelRegistry(
            $this->createMock(AssetHelper::class),
            $this->root,
            $this->cipher,
            'prod',
        );
    }

    private function writePlaintextRegistry(): void
    {
        file_put_contents(
            $this->registryPath(),
            json_encode([
                'directory' => [[
                    'key' => 'private-provider',
                    'custom' => true,
                    'server' => 'https://provider.example/v1',
                    'api_key' => 'registry-secret',
                    'headers' => [[
                        'key' => 'X-Api-Key',
                        'value' => 'header-secret',
                    ]],
                    'models' => [],
                ]],
            ], JSON_THROW_ON_ERROR),
        );
    }

    private function registryPath(): string
    {
        return $this->root . '/config/registry/registry.json';
    }
}
