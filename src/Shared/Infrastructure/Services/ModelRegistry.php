<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Ai\Domain\ValueObjects\ReasoningProfile;
use ArrayAccess;
use Easy\Container\Attributes\Inject;
use JsonException;
use RuntimeException;
use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Security\ModelRegistrySecretCipher;
use Symfony\Component\Filesystem\Filesystem;

class ModelRegistry implements ArrayAccess
{
    private const OPENROUTER_FUSION_MODELS = [
        [
            'custom' => true,
            'type' => 'llm',
            'key' => 'openrouter/fusion:general-budget',
            'name' => 'Fusion Budget',
            'description' => 'OpenRouter Fusion budget preset for multi-model analysis with a lower-cost panel.',
            'provider' => [
                'name' => 'OpenRouter',
            ],
            'enabled' => false,
            'modalities' => [
                'input' => [
                    'text',
                ],
                'output' => [
                    'text',
                ],
            ],
            'capabilities' => [
                'streaming' => true,
                'function_calling' => false,
            ],
            'rates' => [
                [
                    'key' => 'openrouter/fusion:general-budget-input',
                    'type' => 'input',
                    'unit' => 'token',
                ],
                [
                    'key' => 'openrouter/fusion:general-budget-output',
                    'type' => 'output',
                    'unit' => 'token',
                ],
            ],
            'config' => [
                'openrouter_model' => 'openrouter/fusion',
                'fusion_mode' => 'preset',
                'fusion_preset' => 'general-budget',
                'premium' => true,
            ],
        ],
        [
            'custom' => true,
            'type' => 'llm',
            'key' => 'openrouter/fusion:general-high',
            'name' => 'Fusion Quality',
            'description' => 'OpenRouter Fusion quality preset for premium multi-model analysis and expert critique.',
            'provider' => [
                'name' => 'OpenRouter',
            ],
            'enabled' => false,
            'modalities' => [
                'input' => [
                    'text',
                ],
                'output' => [
                    'text',
                ],
            ],
            'capabilities' => [
                'streaming' => true,
                'function_calling' => false,
            ],
            'rates' => [
                [
                    'key' => 'openrouter/fusion:general-high-input',
                    'type' => 'input',
                    'unit' => 'token',
                ],
                [
                    'key' => 'openrouter/fusion:general-high-output',
                    'type' => 'output',
                    'unit' => 'token',
                ],
            ],
            'config' => [
                'openrouter_model' => 'openrouter/fusion',
                'fusion_mode' => 'preset',
                'fusion_preset' => 'general-high',
                'premium' => true,
            ],
        ],
    ];

    private ?array $registry = null;
    private ModelRegistryStorageGuard $storageGuard;
    private Filesystem $filesystem;

    public function __construct(
        private AssetHelper $helper,
        #[Inject('config.dirs.root')]
        private string $root,
        private ModelRegistrySecretCipher $secretCipher,
        #[Inject('config.environment')]
        private string $environment = 'install',
        #[Inject('config.security.model_registry_legacy_read_enabled')]
        private string $legacyReadMode = 'disabled',
        ?ModelRegistryStorageGuard $storageGuard = null,
        ?Filesystem $filesystem = null,
    ) {
        $this->storageGuard = $storageGuard
            ?? new ModelRegistryStorageGuard();
        $this->filesystem = $filesystem ?? new Filesystem();
        $this->load();
    }

    public function toArray(): array
    {
        return $this->registry;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->registry[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->registry[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->registry[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->registry[$offset]);
    }

    public function getRegistry(): array
    {
        return $this->registry;
    }

    public function save(): void
    {
        $stored = $this->storageGuard->containsSecrets($this->registry)
            ? $this->secretCipher->encrypt($this->registry)
            : $this->registry;

        try {
            $encoded = json_encode(
                $stored,
                JSON_THROW_ON_ERROR
                    | JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_LINE_TERMINATORS,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry cannot be persisted.',
                previous: $exception,
            );
        }

        $path = $this->root . '/config/registry/registry.json';
        $this->filesystem->dumpFile($path, $encoded . PHP_EOL);
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->filesystem->chmod($path, 0600);
        }
    }

    public function import(): void
    {
        $importPath = $this->root . '/config/registry/import.json';
        if (!file_exists($importPath)) {
            return;
        }

        $import = json_decode(file_get_contents($importPath), true);
        if (!$import || empty($import['directory'])) {
            return;
        }

        $directory = $this->registry['directory'];
        $dirty = false;

        $svcIndex = [];
        foreach ($directory as $idx => $svc) {
            $svcIndex[$svc['key']] = $idx;
        }

        foreach ($import['directory'] as $importSvc) {
            $svcKey = $importSvc['key'];

            foreach ($importSvc['models'] as $importModel) {
                if (!isset($svcIndex[$svcKey])) {
                    $importModel['custom'] = true;
                    $newSvc = $importSvc;
                    $newSvc['models'] = [$importModel];
                    $directory[] = $newSvc;
                    $svcIndex[$svcKey] = count($directory) - 1;
                    $dirty = true;
                    continue;
                }

                $si = $svcIndex[$svcKey];

                $found = false;
                foreach ($directory[$si]['models'] as $mi => $m) {
                    if ($m['key'] === $importModel['key']) {
                        if (empty($directory[$si]['models'][$mi]['custom'])) {
                            $directory[$si]['models'][$mi]['custom'] = true;
                            $dirty = true;
                        }
                        $found = true;
                        break;
                    }
                }

                if (!$found) {
                    $importModel['custom'] = true;
                    $directory[$si]['models'][] = $importModel;
                    $dirty = true;
                }
            }
        }

        if ($dirty) {
            $this->registry['directory'] = $directory;
            $this->save();
        }
    }

    public function load(): void
    {
        $this->registry = json_decode(
            file_get_contents($this->root . '/config/registry/base.json'),
            true
        ) ?? [];

        if (file_exists($this->root . '/config/registry/registry.json')) {
            $registry = $this->readStoredRegistry();

            // Merge here
            $this->registry = $this->merge($this->registry, $registry);
        }

        $this->seedOpenRouterFusionModels();
        $this->normalizeReasoningProfiles();
    }

    /** @return array<string,mixed> */
    private function readStoredRegistry(): array
    {
        $path = $this->root . '/config/registry/registry.json';
        try {
            $stored = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The model registry storage is invalid.',
                previous: $exception,
            );
        }
        if (!is_array($stored)) {
            throw new RuntimeException('The model registry storage is invalid.');
        }

        if ($this->secretCipher->isEnvelope($stored)) {
            return $this->secretCipher->decrypt($stored);
        }

        if (
            strtolower(trim($this->environment)) === 'prod'
            && $this->legacyReadMode !== 'enabled'
            && $this->storageGuard->containsSecrets($stored)
        ) {
            throw new RuntimeException(
                'Plaintext model registry secrets are forbidden in production.',
            );
        }

        return $stored;
    }

    private function seedOpenRouterFusionModels(): void
    {
        if (!isset($this->registry['directory']) || !is_array($this->registry['directory'])) {
            return;
        }

        foreach ($this->registry['directory'] as &$service) {
            if (!$this->isOpenRouterCustomService($service)) {
                continue;
            }

            $existing = [];
            foreach ($service['models'] ?? [] as $model) {
                if (isset($model['key'])) {
                    $existing[$model['key']] = true;
                }
            }

            $service['models'] ??= [];

            foreach (self::OPENROUTER_FUSION_MODELS as $model) {
                if (isset($existing[$model['key']])) {
                    continue;
                }

                $service['models'][] = $model;
            }

            $types = $service['allowed_custom_types'] ?? ['llm'];
            $types[] = 'llm';
            $service['allowed_custom_types'] = array_values(array_unique($types));
        }

        unset($service);
    }

    private function isOpenRouterCustomService(array $service): bool
    {
        if (!($service['custom'] ?? false)) {
            return false;
        }

        $name = strtolower((string) ($service['name'] ?? ''));
        $server = strtolower((string) ($service['server'] ?? ''));

        return $name === 'openrouter'
            || str_contains($server, 'openrouter.ai/api');
    }

    private function normalizeReasoningProfiles(): void
    {
        if (!isset($this->registry['directory']) || !is_array($this->registry['directory'])) {
            return;
        }

        foreach ($this->registry['directory'] as &$service) {
            if (!isset($service['models']) || !is_array($service['models'])) {
                continue;
            }

            foreach ($service['models'] as &$model) {
                if (!array_key_exists('reasoning', $model['capabilities'] ?? [])) {
                    continue;
                }

                $profile = ReasoningProfile::normalize($model['capabilities']['reasoning']);
                if ($profile === null) {
                    unset($model['capabilities']['reasoning']);
                    continue;
                }

                $model['capabilities']['reasoning'] = $profile;
            }
            unset($model);
        }
        unset($service);
    }

    private function merge(array $base, array $override): array
    {
        if (!isset($override['directory'])) {
            return $base;
        }

        $map = [];
        foreach ($base['directory'] as $item) {
            $models = [];
            foreach ($item['models'] as $model) {
                $models[$model['key']] = $model;
            }

            $map[$item['key']] = $item;
            $map[$item['key']]['models'] = $models;
        }

        foreach ($override['directory'] as $item) {
            if (!isset($item['key'])) {
                continue;
            }

            $key = $item['key'];
            if (!isset($map[$key])) {
                if (isset($item['custom']) && $item['custom']) {
                    $models = [];
                    foreach ($item['models'] as $model) {
                        $models[$model['key']] = $model;
                    }

                    $map[$key] = $item;
                    $map[$key]['models'] = $models;
                }

                continue;
            }

            foreach (['server', 'api_key', 'headers', 'allowed_custom_types'] as $field) {
                if (array_key_exists($field, $item)) {
                    $map[$key][$field] = $item[$field];
                }
            }

            foreach ($item['models'] as $model) {
                if (!isset($map[$key]['models'][$model['key']])) {
                    if (isset($model['custom']) && $model['custom']) {
                        $map[$key]['models'][$model['key']] = $model;
                    }

                    continue;
                }

                // Override following properties:
                // - name
                // - description
                // - enabled
                if (isset($model['name'])) {
                    $map[$key]['models'][$model['key']]['name'] = $model['name'];
                }

                if (isset($model['description'])) {
                    $map[$key]['models'][$model['key']]['description'] = $model['description'];
                }

                if (isset($model['enabled'])) {
                    $map[$key]['models'][$model['key']]['enabled'] = $model['enabled'];
                }
            }
        }

        $map = array_values($map);
        foreach ($map as &$item) {
            $item['models'] = array_values($item['models']);
        }

        $base = $this->registry;
        $base['directory'] = $map;
        return $base;
    }
}
