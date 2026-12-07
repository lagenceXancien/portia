<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Shared\Infrastructure\Services\ModelCatalogReader as Reader;

/**
 * Each provider's own list of models, and what the admin can do with each
 * one (06/12).
 *
 * The admin picks from it the models Portia offers. A text model works as
 * soon as it is added: every one is spoken to the same way. An image or a
 * video model works only when Portia has its card, which says which settings
 * the studio shows and what a generation costs; the others are listed, not
 * offered. A provider with no list to read shows the models Portia knows.
 */
class ModelCatalog
{
    /** A provider with no list to read: the models Portia knows for it. */
    private const LOCAL = 'local';

    public function __construct(
        private ModelRegistry $registry,
        private ModelCatalogCards $cards,
        private ModelCatalogReader $reader,
        private ModelCatalogPrices $prices,
    ) {
    }

    /**
     * The registry's services: those with a catalog to read first, then the
     * others with the models Portia knows for them.
     *
     * @return list<array{key: string, name: string, ready: bool, catalog: bool}>
     */
    public function providers(): array
    {
        $out = [[], []];
        foreach ($this->registry['directory'] as $service) {
            $kind = $this->kind($service);
            if ($kind === null || ($kind === self::LOCAL && !$this->cards->hasLocalModels($service))) {
                continue;
            }
            $online = $kind !== self::LOCAL;
            $out[$online ? 0 : 1][] = [
                'key' => $service['key'],
                'name' => $service['name'] ?? $service['key'],
                'ready' => !$online || $this->reader->ready($kind),
                'catalog' => $online,
            ];
        }

        return [...$out[0], ...$out[1]];
    }

    /**
     * A provider's models, each with what the admin can do with it:
     * added (on or off), addable, or not supported by Portia yet.
     *
     * @return array{read_at: ?int, credits_per_usd: ?float, models: list<array<string,mixed>>}
     */
    public function list(string $serviceKey): array
    {
        [$service, $kind] = $this->service($serviceKey);
        $perUsd = $this->prices->creditsPerUsd();
        if ($kind === self::LOCAL) {
            return ['read_at' => null, 'credits_per_usd' => $perUsd, 'models' => $this->cards->local($service)];
        }

        $catalog = $this->reader->read($kind);

        return [
            'read_at' => $catalog['read_at'],
            'credits_per_usd' => $perUsd,
            'models' => $this->states($service, $kind, $catalog['models']),
        ];
    }

    /** The next list asks the provider again. */
    public function refresh(string $serviceKey): void
    {
        $kind = $this->service($serviceKey)[1];
        if ($kind !== self::LOCAL) {
            $this->reader->forget($kind);
        }
    }

    /**
     * Puts a model of the catalog on, adding it to the registry first when
     * it is not there. A text model with a known price gets its credit rates
     * from the provider's price and the credits a dollar buys.
     *
     * @return array{model: array<string,mixed>, priced: bool}
     */
    public function add(string $serviceKey, string $modelId): array
    {
        [$service, $kind] = $this->service($serviceKey);
        $key = $this->registryKey($service, $kind, $modelId);

        $model = $this->addKnown($service, $kind, $key, $modelId);
        if ($model !== null) {
            return ['model' => $model, 'priced' => true];
        }
        if ($kind === self::LOCAL) {
            throw new ModelCatalogException('Portia cannot use this model yet.');
        }

        return $this->addNew($service, $kind, $key, $modelId);
    }

    /** @param list<array<string,mixed>> $entries */
    private function states(array $service, string $kind, array $entries): array
    {
        $known = $this->cards->known($service, $kind);
        $importable = $this->cards->importable();
        $allowed = $this->allowedTypes($service);
        $models = [];
        foreach ($entries as $entry) {
            $key = $this->registryKey($service, $kind, $entry['id']);
            $card = $known[$key] ?? ($kind === Reader::FAL ? $known['/' . $entry['id']] ?? null : null);
            $entry['key'] = $card['key'] ?? $key;
            $entry['state'] = match (true) {
                $card !== null => ($card['enabled'] ?? false) === true ? 'active' : 'inactive',
                isset($importable[$key]), in_array($entry['type'], $allowed, true) => 'addable',
                default => 'unsupported',
            };
            $models[] = $entry;
        }

        return $models;
    }

    /** A model the registry has, or a card Portia ships: switched on. */
    private function addKnown(array $service, string $kind, string $key, string $modelId): ?array
    {
        $card = $kind === self::LOCAL
            ? ($this->cards->importableFor($service['key'])[$modelId]['id'] ?? null)
            : ($this->cards->importable()[$key] ?? null);
        if ($this->cards->find($key) === null && $card !== null) {
            $this->registry->import([$card]);
        }
        if ($this->cards->find($key) === null && $kind === Reader::FAL) {
            $key = $this->cards->known($service, $kind)['/' . $modelId]['key'] ?? $key;
        }

        return $this->cards->find($key) !== null ? $this->cards->enable($key) : null;
    }

    /** @return array{model: array<string,mixed>, priced: bool} */
    private function addNew(array $service, string $kind, string $key, string $modelId): array
    {
        $entry = null;
        foreach ($this->reader->read($kind)['models'] as $candidate) {
            if ($candidate['id'] === $modelId) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null || !in_array($entry['type'], $this->allowedTypes($service), true)) {
            throw new ModelCatalogException('Portia cannot use this model yet.');
        }

        $model = $this->cards->append($service['key'], $this->cards->card($key, $entry));

        return ['model' => $model, 'priced' => $this->prices->price($key, $entry)];
    }

    /** @return list<string> */
    private function allowedTypes(array $service): array
    {
        $allowed = $service['allowed_custom_types'] ?? [];
        if (($service['custom'] ?? false) && in_array('llm', $allowed, true)) {
            $allowed[] = 'rerank';
        }

        return $allowed;
    }

    /** @return array{0: array<string,mixed>, 1: string} */
    private function service(string $serviceKey): array
    {
        foreach ($this->registry['directory'] as $service) {
            $kind = $service['key'] === $serviceKey ? $this->kind($service) : null;
            if ($kind !== null) {
                return [$service, $kind];
            }
        }

        throw new ModelCatalogException('This provider has no catalog.');
    }

    private function kind(array $service): ?string
    {
        if ($service['custom'] ?? false) {
            $name = strtolower((string) ($service['name'] ?? ''));
            $server = strtolower((string) ($service['server'] ?? ''));

            return $name === 'openrouter' || str_contains($server, 'openrouter.ai/api') ? Reader::OPENROUTER : null;
        }

        $online = [Reader::ANTHROPIC, Reader::OPENAI, Reader::XAI, Reader::FAL];

        return match (true) {
            in_array($service['key'], $online, true) => $service['key'],
            // Web search, Composio: tools, not models.
            $service['key'] === 'capabilities' => null,
            default => self::LOCAL,
        };
    }

    private function registryKey(array $service, string $kind, string $modelId): string
    {
        // The prefix the admin's « Add model » puts before a custom server's models.
        $prefix = str_replace(' ', '-', strtolower((string) $service['name'])) . '/';

        return $kind === Reader::OPENROUTER ? $prefix . $modelId : $modelId;
    }
}
