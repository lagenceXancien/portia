<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Each provider's own list of models, read from the provider (06/12).
 *
 * The admin picks from it the models Portia offers. A text model works as
 * soon as it is added: every one is spoken to the same way. An image or a
 * video model works only when Portia has its card, which says which settings
 * the studio shows and what a generation costs; the others are listed, not
 * offered.
 */
class ModelCatalog
{
    /** A catalog is read again once a day, or when the admin asks. */
    private const TTL = 86400;

    /** The messages the admin reads, translated by the page. */
    public const UNREAD = 'The provider did not give its list of models.';

    private const ANTHROPIC = 'anthropic';
    private const OPENAI = 'openai';
    private const XAI = 'xai';
    private const FAL = 'falai';
    private const OPENROUTER = 'openrouter';
    /** A provider with no list to read: the models Portia knows for it. */
    private const LOCAL = 'local';

    public function __construct(
        private ModelRegistry $registry,
        private ClientInterface $client,
        private RequestFactoryInterface $requests,
        private Dispatcher $dispatcher,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        #[Inject('option.anthropic.api_key')]
        private ?string $anthropicKey = null,
        #[Inject('option.openai.api_secret_key')]
        private ?string $openaiKey = null,
        #[Inject('option.xai.api_key')]
        private ?string $xaiKey = null,
        #[Inject('option.falai.api_key')]
        private ?string $falKey = null,
        #[Inject('option.credit_rate')]
        private ?array $creditRates = null,
        #[Inject('option.model_catalog.credits_per_usd')]
        private mixed $creditsPerUsd = null,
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
        $online = [];
        $local = [];
        foreach ($this->registry['directory'] as $service) {
            $kind = $this->kind($service);
            if ($kind === self::LOCAL && ($service['models'] ?? []) === [] && $this->importableFor($service['key']) === []) {
                continue;
            }
            if ($kind !== null) {
                $p = ['key' => $service['key'], 'name' => $service['name'] ?? $service['key'], 'ready' => $kind === self::LOCAL || $this->key($kind) !== '', 'catalog' => $kind !== self::LOCAL];
                $kind === self::LOCAL ? $local[] = $p : $online[] = $p;
            }
        }

        return [...$online, ...$local];
    }

    /**
     * A provider's models, each with what the admin can do with it:
     * added (on or off), addable, or not supported by Portia yet.
     *
     * @return array{read_at: int, credits_per_usd: ?float, models: list<array<string,mixed>>}
     */
    public function list(string $serviceKey, bool $refresh = false): array
    {
        [$service, $kind] = $this->service($serviceKey);
        if ($kind === self::LOCAL) {
            return ['read_at' => null, 'credits_per_usd' => $this->creditsPerUsd(), 'models' => $this->local($service)];
        }
        $catalog = $this->read($kind, $refresh);

        $known = $this->known($service, $kind);
        $importable = $this->importable();
        $allowed = $this->allowedTypes($service);
        $models = [];
        foreach ($catalog['models'] as $entry) {
            $key = $this->registryKey($service, $kind, $entry['id']);
            $card = $known[$key] ?? ($kind === self::FAL ? $known['/' . $entry['id']] ?? null : null);
            $entry['key'] = $card['key'] ?? $key;
            $entry['state'] = match (true) {
                $card !== null => ($card['enabled'] ?? false) === true ? 'active' : 'inactive',
                isset($importable[$key]), in_array($entry['type'], $allowed, true) => 'addable',
                default => 'unsupported',
            };
            $models[] = $entry;
        }

        return ['read_at' => $catalog['read_at'], 'credits_per_usd' => $this->creditsPerUsd(), 'models' => $models];
    }

    /**
     * Puts a model of the catalog on, adding it to the registry first when
     * it is not there. A text model with a known price gets its credit rates
     * from the provider's price and the credits a dollar buys.
     *
     * @return array{model: array<string,mixed>, priced: bool}
     */
    public function add(string $serviceKey, string $id): array
    {
        [$service, $kind] = $this->service($serviceKey);
        $key = $this->registryKey($service, $kind, $id);
        if ($kind === self::LOCAL) {
            $card = $this->importableFor($serviceKey)[$id] ?? null;
            if ($this->find($key) === null && $card !== null) {
                $this->registry->import([$card['id']]);
            }
            if ($this->find($key) === null) {
                throw new ModelCatalogException('Portia cannot use this model yet.');
            }

            return ['model' => $this->enable($key), 'priced' => true];
        }

        // Already there, or a card Portia ships: switch it on.
        $importable = $this->importable();
        if ($this->find($key) === null && isset($importable[$key])) {
            $this->registry->import([$importable[$key]]);
        }
        if ($this->find($key) === null && $kind === self::FAL) {
            $key = $this->known($service, $kind)['/' . $id]['key'] ?? $key;
        }
        if ($this->find($key) !== null) {
            return ['model' => $this->enable($key), 'priced' => true];
        }

        $entry = null;
        foreach ($this->read($kind, false)['models'] as $m) {
            if ($m['id'] === $id) {
                $entry = $m;
                break;
            }
        }
        if ($entry === null || !in_array($entry['type'], $this->allowedTypes($service), true)) {
            throw new ModelCatalogException('Portia cannot use this model yet.');
        }

        $model = $this->card($key, $entry);
        $directory = $this->registry['directory'];
        foreach ($directory as &$s) {
            if ($s['key'] === $serviceKey) {
                $s['models'][] = $model;
            }
        }
        unset($s);
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return ['model' => $model, 'priced' => $this->price($key, $entry)];
    }

    public function saveCreditsPerUsd(?float $value): void
    {
        $this->creditsPerUsd = $value !== null && $value > 0 ? $value : null;
        $this->dispatcher->dispatch(new SaveOptionCommand('model_catalog', json_encode(['credits_per_usd' => $this->creditsPerUsd])));
    }

    /** The card of a model the registry did not have, as the admin's « Add model » writes it. */
    private function card(string $key, array $entry): array
    {
        $model = ['custom' => true, 'enabled' => true, 'type' => $entry['type'], 'key' => $key, 'name' => $entry['name']];
        if ($entry['description'] !== '') {
            $model['description'] = $entry['description'];
        }
        if ($entry['author'] !== null) {
            $model['provider'] = ['name' => $entry['author']];
        }

        if ($entry['type'] === 'llm') {
            $model['rates'] = [
                ['key' => $key . '-input', 'type' => 'input', 'unit' => 'token'],
                ['key' => $key . '-output', 'type' => 'output', 'unit' => 'token'],
            ];
            $model['modalities'] = ['input' => $entry['vision'] ? ['text', 'image'] : ['text'], 'output' => ['text']];
            $model['capabilities'] = array_filter(['streaming' => true, 'function_calling' => $entry['tools']]);
            if ($entry['context'] !== null) {
                $model['specs'] = ['context_window' => $entry['context']];
            }
        } else {
            $model['rates'] = [['key' => $key, 'type' => null, 'unit' => $entry['type'] === 'rerank' ? 'search' : 'token']];
        }

        return $model;
    }

    /** Writes the credit rates of a new text model; false when its price stays to set by hand. */
    private function price(string $key, array $entry): bool
    {
        $ratio = $this->creditsPerUsd();
        if ($entry['type'] !== 'llm' || $ratio === null || $entry['input'] === null || $entry['output'] === null) {
            return false;
        }

        // Rates are in credits per token; catalog prices in dollars per million tokens.
        $rates = $this->creditRates ?? [];
        $rates[$key . '-input'] = $this->number($entry['input'] / 1_000_000 * $ratio);
        $rates[$key . '-output'] = $this->number($entry['output'] / 1_000_000 * $ratio);
        $this->dispatcher->dispatch(new SaveOptionCommand('credit_rate', json_encode($rates)));
        $this->creditRates = $rates;

        return true;
    }

    private function enable(string $key): array
    {
        $directory = $this->registry['directory'];
        $model = null;
        foreach ($directory as &$service) {
            foreach ($service['models'] as &$m) {
                if ($m['key'] === $key) {
                    $m['enabled'] = true;
                    $model = $m;
                }
            }
            unset($m);
        }
        unset($service);
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return $model;
    }

    private function find(string $key): ?array
    {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $m) {
                if ($m['key'] === $key) {
                    return $m;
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
    private function known(array $service, string $kind): array
    {
        $known = [];
        // A custom server's models are looked up by key alone, wherever they sit.
        $services = $kind === self::OPENROUTER ? $this->registry['directory'] : [$service];
        foreach ($services as $s) {
            foreach ($s['models'] ?? [] as $m) {
                $known[$m['key']] = $m;
                if ($kind === self::FAL) {
                    $known['/' . $m['key']] ??= $m;
                    $config = $m['config'] ?? [];
                    array_walk_recursive($config, function ($v) use (&$known, $m) {
                        if (is_string($v) && preg_match('#^/[\w.-]+/[\w./-]+$#', $v)) {
                            $known[$v] ??= $m;
                        }
                    });
                }
            }
        }

        return $known;
    }

    /** @return array<string,string> registry key => import id, for the cards Portia ships but has not added */
    private function importable(): array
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
    private function importableFor(string $serviceKey): array
    {
        $out = [];
        foreach ($this->registry->importable() as $entry) {
            if ($entry['service'] === $serviceKey && !$entry['imported'] && $entry['available']) {
                $out[$entry['key']] = $entry;
            }
        }

        return $out;
    }

    /** A provider without a catalog: its models in the registry, then the cards Portia ships for it. */
    private function local(array $service): array
    {
        $models = [];
        foreach ($service['models'] ?? [] as $m) {
            $models[] = $this->entry($m['key'], $m['name'] ?? $m['key'], (string) ($m['type'] ?? 'other'), (string) ($m['description'] ?? ''), null, null, false, false)
                + ['key' => $m['key'], 'state' => ($m['enabled'] ?? false) === true ? 'active' : 'inactive'];
        }
        foreach ($this->importableFor($service['key']) as $key => $card) {
            $models[] = $this->entry($key, $card['name'], (string) ($card['type'] ?? 'other'), (string) ($card['description'] ?? ''), null, null, false, false)
                + ['key' => $key, 'state' => 'addable'];
        }

        return $models;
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
            if ($service['key'] === $serviceKey && ($kind = $this->kind($service)) !== null) {
                return [$service, $kind];
            }
        }

        throw new ModelCatalogException('This provider has no catalog.');
    }

    private function kind(array $service): ?string
    {
        if ($service['custom'] ?? false) {
            $name = strtolower((string) ($service['name'] ?? ''));
            return $name === 'openrouter' || str_contains(strtolower((string) ($service['server'] ?? '')), 'openrouter.ai/api') ? self::OPENROUTER : null;
        }

        return match (true) {
            in_array($service['key'], [self::ANTHROPIC, self::OPENAI, self::XAI, self::FAL], true) => $service['key'],
            // Web search, Composio: tools, not models.
            $service['key'] === 'capabilities' => null,
            default => self::LOCAL,
        };
    }

    private function registryKey(array $service, string $kind, string $id): string
    {
        // The prefix the admin's « Add model » puts before a custom server's models.
        return $kind === self::OPENROUTER ? str_replace(' ', '-', strtolower((string) $service['name'])) . '/' . $id : $id;
    }

    private function key(string $kind): string
    {
        return trim((string) match ($kind) {
            self::ANTHROPIC => $this->anthropicKey,
            self::OPENAI => $this->openaiKey,
            self::XAI => $this->xaiKey,
            default => 'public',
        });
    }

    private function creditsPerUsd(): ?float
    {
        return is_numeric($this->creditsPerUsd) && (float) $this->creditsPerUsd > 0 ? (float) $this->creditsPerUsd : null;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
    }

    /** @return array{read_at: int, models: list<array<string,mixed>>} */
    private function read(string $kind, bool $refresh): array
    {
        $file = $this->cacheDir . '/model-catalog/' . $kind . '.json';
        if (!$refresh && is_file($file) && filemtime($file) > time() - self::TTL) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        if ($this->key($kind) === '') {
            throw new ModelCatalogException('Add the provider key first.');
        }

        $catalog = ['read_at' => time(), 'models' => match ($kind) {
            self::OPENROUTER => $this->openRouter(),
            self::ANTHROPIC => $this->anthropic(),
            self::FAL => $this->fal(),
            default => $this->openAiShaped($kind),
        }];
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        file_put_contents($file, json_encode($catalog));

        return $catalog;
    }

    private function openRouter(): array
    {
        $models = [];
        foreach ($this->get('https://openrouter.ai/api/v1/models?output_modalities=all')['data'] ?? [] as $m) {
            $out = $m['architecture']['output_modalities'] ?? ['text'];
            $type = match (true) {
                in_array('video', $out, true) => 'video',
                in_array('image', $out, true) => 'image',
                in_array('embeddings', $out, true) => 'embedding',
                in_array('rerank', $out, true) => 'rerank',
                in_array('speech', $out, true), in_array('audio', $out, true), in_array('transcription', $out, true) => 'audio',
                in_array('text', $out, true) => 'llm',
                default => 'other',
            };
            $price = fn (string $k): ?float => is_numeric($m['pricing'][$k] ?? null) && (float) $m['pricing'][$k] >= 0 ? round((float) $m['pricing'][$k] * 1_000_000, 6) : null;
            $models[] = $this->entry(
                $m['id'],
                $m['name'] ?? $m['id'],
                $type,
                $m['description'] ?? '',
                trim((string) strstr((string) ($m['name'] ?? ''), ':', true)) ?: null,
                $m['context_length'] ?? null,
                in_array('image', $m['architecture']['input_modalities'] ?? [], true),
                in_array('tools', $m['supported_parameters'] ?? [], true),
                $type === 'llm' ? $price('prompt') : null,
                $type === 'llm' ? $price('completion') : null,
            );
        }

        return $models;
    }

    private function anthropic(): array
    {
        $models = [];
        $after = null;
        do {
            $page = $this->get('https://api.anthropic.com/v1/models?limit=1000' . ($after ? '&after_id=' . rawurlencode($after) : ''), [
                'x-api-key' => $this->key(self::ANTHROPIC),
                'anthropic-version' => '2023-06-01',
            ]);
            foreach ($page['data'] ?? [] as $m) {
                $models[] = $this->entry($m['id'], $m['display_name'] ?? $m['id'], 'llm', '', 'Anthropic', $m['max_input_tokens'] ?: null, (bool) ($m['capabilities']['image_input']['supported'] ?? true), true);
            }
            $after = ($page['has_more'] ?? false) ? ($page['last_id'] ?? null) : null;
        } while ($after !== null);

        return $models;
    }

    /** OpenAI and xAI: a bare list of ids, no prices. */
    private function openAiShaped(string $kind): array
    {
        $url = $kind === self::XAI ? 'https://api.x.ai/v1/models' : 'https://api.openai.com/v1/models';
        $models = [];
        foreach ($this->get($url, ['Authorization' => 'Bearer ' . $this->key($kind)])['data'] ?? [] as $m) {
            $id = (string) $m['id'];
            // The list says nothing of what a model does; its name does.
            $type = match (true) {
                (bool) preg_match('/image|dall-e|imagine/i', $id) => 'image',
                (bool) preg_match('/video|sora/i', $id) => 'video',
                (bool) preg_match('/embed/i', $id) => 'embedding',
                (bool) preg_match('/tts|whisper|transcri|audio|realtime|speech/i', $id) => 'audio',
                (bool) preg_match('/moderation/i', $id) => 'other',
                default => 'llm',
            };
            $models[] = $this->entry($id, $id, $type, '', $kind === self::XAI ? 'xAI' : 'OpenAI', null, true, true);
        }

        return $models;
    }

    private function fal(): array
    {
        $models = [];
        $cursor = null;
        $headers = trim((string) $this->falKey) !== '' ? ['Authorization' => 'Key ' . trim((string) $this->falKey)] : [];
        do {
            $page = $this->get('https://api.fal.ai/v1/models?status=active&limit=100' . ($cursor ? '&cursor=' . rawurlencode($cursor) : ''), $headers);
            foreach ($page['models'] ?? [] as $m) {
                $category = (string) ($m['metadata']['category'] ?? '');
                $type = match (true) {
                    str_ends_with($category, '-video') || str_starts_with($category, 'video') => 'video',
                    str_ends_with($category, '-image') || str_starts_with($category, 'image') => 'image',
                    str_contains($category, 'audio') || str_contains($category, 'speech') => 'audio',
                    default => 'other',
                };
                $models[] = $this->entry($m['endpoint_id'], $m['metadata']['display_name'] ?? $m['endpoint_id'], $type, $m['metadata']['description'] ?? '', null, null, false, false) + ['category' => $category];
            }
            $cursor = ($page['has_more'] ?? false) ? ($page['next_cursor'] ?? null) : null;
        } while ($cursor !== null);

        return $models;
    }

    private function entry(string $id, string $name, string $type, string $description, ?string $author, ?int $context, bool $vision, bool $tools, ?float $input = null, ?float $output = null): array
    {
        return compact('id', 'name', 'type', 'description', 'author', 'context', 'vision', 'tools', 'input', 'output');
    }

    private function get(string $url, array $headers = []): array
    {
        $request = $this->requests->createRequest('GET', $url)->withHeader('Accept', 'application/json');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->client->sendRequest($request);
        if ($response->getStatusCode() !== 200) {
            throw new ModelCatalogException(self::UNREAD);
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            throw new ModelCatalogException(self::UNREAD);
        }

        return $data;
    }
}
