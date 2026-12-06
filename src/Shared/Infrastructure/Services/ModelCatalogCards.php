<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Shared\Infrastructure\Services\ModelCatalogReader as Reader;

/** The registry's cards, as the model catalog reads and writes them (06/12). */
class ModelCatalogCards
{
    public function __construct(private ModelRegistry $registry)
    {
    }

    /** Puts a new card in its service and keeps the registry. */
    public function append(string $serviceKey, array $model): array
    {
        $directory = $this->registry['directory'];
        foreach ($directory as &$svc) {
            if ($svc['key'] === $serviceKey) {
                $svc['models'][] = $model;
            }
        }
        unset($svc);
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return $model;
    }

    /** The card of a model the registry did not have, as the admin's « Add model » writes it. */
    public function card(string $key, array $entry): array
    {
        $model = ['custom' => true, 'enabled' => true, 'type' => $entry['type']];
        $model += ['key' => $key, 'name' => $entry['name']];
        $model += array_filter([
            'description' => $entry['description'],
            'provider' => $entry['author'] !== null ? ['name' => $entry['author']] : null,
        ]);

        if ($entry['type'] !== 'llm') {
            $unit = $entry['type'] === 'rerank' ? 'search' : 'token';
            $model['rates'] = [['key' => $key, 'type' => null, 'unit' => $unit]];

            return $model;
        }

        $model['rates'] = [
            ['key' => $key . '-input', 'type' => 'input', 'unit' => 'token'],
            ['key' => $key . '-output', 'type' => 'output', 'unit' => 'token'],
        ];
        $model['modalities'] = ['input' => $entry['vision'] ? ['text', 'image'] : ['text'], 'output' => ['text']];
        $model['capabilities'] = array_filter(['streaming' => true, 'function_calling' => $entry['tools']]);
        if ($entry['context'] !== null) {
            $model['specs'] = ['context_window' => $entry['context']];
        }

        return $model;
    }

    public function enable(string $key): array
    {
        $directory = $this->registry['directory'];
        $model = null;
        foreach ($directory as &$service) {
            foreach ($service['models'] as &$candidate) {
                if ($candidate['key'] === $key) {
                    $candidate['enabled'] = true;
                    $model = $candidate;
                }
            }
            unset($candidate);
        }
        unset($service);
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return $model;
    }

    public function find(string $key): ?array
    {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if ($model['key'] === $key) {
                    return $model;
                }
            }
        }

        return null;
    }

    /**
     * The registry's models a catalog entry can match: by key, and for fal by
     * every endpoint a card calls (`/fal-ai/flux/dev`), its modes included.
     *
     * @return array<string,array<string,mixed>>
     */
    public function known(array $service, string $kind): array
    {
        $known = [];
        // A custom server's models are looked up by key alone, wherever they sit.
        $services = $kind === Reader::OPENROUTER ? $this->registry['directory'] : [$service];
        foreach ($services as $svc) {
            foreach ($svc['models'] ?? [] as $model) {
                $known[$model['key']] = $model;
                if ($kind === Reader::FAL) {
                    $known += $this->endpoints($model);
                }
            }
        }

        return $known;
    }

    /** @return array<string,array<string,mixed>> each endpoint a fal card calls => the card */
    private function endpoints(array $model): array
    {
        $out = ['/' . $model['key'] => $model];
        $config = $model['config'] ?? [];
        array_walk_recursive($config, function ($value) use (&$out, $model) {
            if (is_string($value) && preg_match('#^/[\w.-]+/[\w./-]+$#', $value)) {
                $out[$value] ??= $model;
            }
        });

        return $out;
    }

    /** @return array<string,string> registry key => import id, for the cards Portia ships but has not added */
    public function importable(): array
    {
        $out = [];
        foreach ($this->registry->importable() as $entry) {
            if (!$entry['imported'] && $entry['available']) {
                $out[$entry['key']] = $entry['id'];
            }
        }

        return $out;
    }

    /** @return array<string,array<string,mixed>> model key => import entry, for one service's cards not added yet */
    public function importableFor(string $serviceKey): array
    {
        $out = [];
        foreach ($this->registry->importable() as $entry) {
            if ($entry['service'] === $serviceKey && !$entry['imported'] && $entry['available']) {
                $out[$entry['key']] = $entry;
            }
        }

        return $out;
    }

    public function hasLocalModels(array $service): bool
    {
        return ($service['models'] ?? []) !== [] || $this->importableFor($service['key']) !== [];
    }

    /** A provider without a catalog: its models in the registry, then the cards Portia ships for it. */
    public function local(array $service): array
    {
        $models = [];
        foreach ($service['models'] ?? [] as $model) {
            $state = ($model['enabled'] ?? false) === true ? 'active' : 'inactive';
            $models[] = $this->localEntry($model, $state);
        }
        foreach ($this->importableFor($service['key']) as $card) {
            $models[] = $this->localEntry($card, 'addable');
        }

        return $models;
    }

    private function localEntry(array $model, string $state): array
    {
        return [
            'id' => $model['key'],
            'key' => $model['key'],
            'name' => $model['name'] ?? $model['key'],
            'type' => (string) ($model['type'] ?? 'other'),
            'description' => (string) ($model['description'] ?? ''),
            'author' => null,
            'context' => null,
            'input' => null,
            'output' => null,
            'state' => $state,
        ];
    }
}
