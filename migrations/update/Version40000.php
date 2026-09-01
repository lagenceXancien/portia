<?php

declare(strict_types=1);

namespace Migrations\Update;

use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Shared\Infrastructure\Migrations\MigrationInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;

class Version40000 implements MigrationInterface
{
    public function __construct(
        private ModelRegistry $registry,
        private FileSystemInterface $fs
    ) {}

    public function up(): void
    {
        $this->migrateRegistryFiles();
        $this->registry->import();
        $this->migrateRegistry();
    }

    private function migrateRegistryFiles(): void
    {
        /**
         * At this point, registry files are already loaded.
         * Since /config/registry/registry.json not available yet, only 
         * base.json is loaded. So once we move the registry.json file, we need
         * to load the registry again to get the updated registry. This action
         * needs to be before the import process as import process itself 
         * creates the registry.json file.
         */


        // Move /config/registry.json file to /config/registry/registry.json
        try {
            $this->fs->move(
                '/config/registry.json',
                '/config/registry/registry.json'
            );
        } catch (Throwable) {
            // This is not a critical error
            // File might not exist yet.
        }

        // Load the registry again to get the updated registry
        $this->registry->load();

        // Remove legacy registry files
        $removable = [
            '/config/registry.base.json',
            '/config/registry.schema.json',
        ];

        foreach ($removable as $file) {
            try {
                $this->fs->delete($file);
            } catch (Throwable) {
                // This is not a critical error
            }
        }
    }

    private function migrateRegistry(): void
    {
        $this->registry->load();
        $registry = $this->registry->getRegistry();
        $directory = $registry['directory'];

        foreach ($directory as $i => $item) {
            foreach ($item['models'] ?? [] as $mi => $model) {
                // Migrate attributes to specs
                $keys = [
                    'reasoning_level',
                    'performance',
                    'intelligence',
                    'speed',
                    'context_window',
                    'max_output_tokens',
                    'knowledge_cutoff'
                ];

                foreach ($keys as $key) {
                    if (isset($model['attributes'][$key])) {
                        if (!isset($model['specs'])) {
                            $model['specs'] = [];
                        }

                        $model['specs'][$key] = $model['attributes'][$key];
                        unset($model['attributes'][$key]);
                    }
                }

                // Migrate legact capabilities to new capabilities
                $capabilities = [];
                $keys = ['tools', 'reasoning'];
                if (isset($model['capabilities'])) {
                    foreach ($keys as $key) {
                        if (in_array($key, $model['capabilities'])) {
                            $capabilities[$key == 'tools' ? 'function_calling' : $key] = true;
                        }
                    }
                }

                // Migrate config to capabilities
                $map = [
                    'tools' => 'function_calling',
                    'stream' => 'streaming',
                ];
                foreach ($map as $key => $newKey) {
                    if (isset($model['config'][$key])) {
                        $capabilities[$newKey] = $model['config'][$key];
                    }
                }

                if (count($capabilities) > 0) {
                    $model['capabilities'] = $capabilities;
                }

                if (isset($model['config']['vision'])) {
                    $model['modalities'] = $model['modalities'] ?? [];

                    $model['modalities']['input'] = array_merge(
                        $model['modalities']['input'] ?? [],
                        ['image']
                    );

                    $model['modalities']['input'] = array_unique(
                        $model['modalities']['input']
                    );
                }

                // Remove redundant keys from config
                $keys = ['titler', 'writer', 'coder', 'stream', 'vision', 'tools'];
                foreach ($keys as $key) {
                    if (isset($model['config'][$key])) {
                        unset($model['config'][$key]);
                    }
                }

                // Enable the model by default
                $model['enabled'] = true;
                $directory[$i]['models'][$mi] = $model;
            }
        }

        foreach ($directory as $i => $item) {
            if (empty($item['custom'])) {
                continue;
            }

            $types = ['llm'];
            if ($item['key'] == 'ollama') {
                $types[] = 'embedding';
            }

            $directory[$i]['allowed_custom_types'] = $types;

            foreach ($directory[$i]['models'] ?? [] as $mi => $_) {
                $directory[$i]['models'][$mi]['custom'] = true;
            }
        }

        $this->registry['directory'] = $directory;
        $this->registry->save();
    }
}
