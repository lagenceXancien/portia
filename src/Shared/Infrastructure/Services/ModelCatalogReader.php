<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Easy\Container\Attributes\Inject;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * Reads a provider's list of models and keeps it a day (06/12). Each entry
 * says what the model does and, when the provider publishes it, its price in
 * dollars per million tokens.
 */
class ModelCatalogReader
{
    public const ANTHROPIC = 'anthropic';
    public const OPENAI = 'openai';
    public const XAI = 'xai';
    public const FAL = 'falai';
    public const OPENROUTER = 'openrouter';

    /** The message the admin reads, translated by the page. */
    public const UNREAD = 'The provider did not give its list of models.';

    /** A catalog is read again once a day, or when the admin asks. */
    private const TTL = 86400;

    /** @var array<string,string> */
    private array $keys;

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requests,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        #[Inject('option.anthropic.api_key')]
        ?string $anthropicKey = null,
        #[Inject('option.openai.api_secret_key')]
        ?string $openaiKey = null,
        #[Inject('option.xai.api_key')]
        ?string $xaiKey = null,
        #[Inject('option.falai.api_key')]
        private ?string $falKey = null,
    ) {
        // OpenRouter's and fal's lists are public: fal's key only lifts its rate limit.
        $this->keys = [self::ANTHROPIC => (string) $anthropicKey, self::OPENAI => (string) $openaiKey];
        $this->keys += [self::XAI => (string) $xaiKey, self::OPENROUTER => 'public', self::FAL => 'public'];
    }

    /** Whether the catalog can be read. */
    public function ready(string $kind): bool
    {
        return $this->key($kind) !== '';
    }

    /** @return array{read_at: int, models: list<array<string,mixed>>} */
    public function read(string $kind): array
    {
        $file = $this->file($kind);
        clearstatcache(true, $file);
        if (is_file($file) && filemtime($file) > time() - self::TTL) {
            $cached = json_decode((string) file_get_contents($file), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        if (!$this->ready($kind)) {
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

    /** The next read asks the provider again: the cached list is dated as stale, not deleted. */
    public function forget(string $kind): void
    {
        is_file($this->file($kind)) && touch($this->file($kind), 0);
    }

    private function file(string $kind): string
    {
        return $this->cacheDir . '/model-catalog/' . $kind . '.json';
    }

    private function key(string $kind): string
    {
        return trim($this->keys[$kind] ?? '');
    }

    private function openRouter(): array
    {
        $models = [];
        foreach ($this->get('https://openrouter.ai/api/v1/models?output_modalities=all')['data'] ?? [] as $model) {
            $type = $this->openRouterType($model['architecture']['output_modalities'] ?? ['text']);
            $models[] = $this->entry([
                'id' => $model['id'],
                'name' => $model['name'] ?? $model['id'],
                'type' => $type,
                'description' => $model['description'] ?? '',
                'author' => trim((string) strstr((string) ($model['name'] ?? ''), ':', true)) ?: null,
                'context' => $model['context_length'] ?? null,
                'vision' => in_array('image', $model['architecture']['input_modalities'] ?? [], true),
                'tools' => in_array('tools', $model['supported_parameters'] ?? [], true),
                'input' => $type === 'llm' ? $this->perMillion($model['pricing']['prompt'] ?? null) : null,
                'output' => $type === 'llm' ? $this->perMillion($model['pricing']['completion'] ?? null) : null,
            ]);
        }

        return $models;
    }

    /** @param list<string> $out */
    private function openRouterType(array $out): string
    {
        $types = ['video' => 'video', 'image' => 'image', 'embeddings' => 'embedding', 'rerank' => 'rerank',
            'speech' => 'audio', 'audio' => 'audio', 'transcription' => 'audio', 'text' => 'llm'];
        foreach ($types as $modality => $type) {
            if (in_array($modality, $out, true)) {
                return $type;
            }
        }

        return 'other';
    }

    /** A price per token, as OpenRouter gives it, in dollars per million tokens. */
    private function perMillion(mixed $price): ?float
    {
        return is_numeric($price) && (float) $price >= 0 ? round((float) $price * 1_000_000, 6) : null;
    }

    private function anthropic(): array
    {
        $models = [];
        $after = null;
        do {
            $query = $after ? '&after_id=' . rawurlencode($after) : '';
            $page = $this->get('https://api.anthropic.com/v1/models?limit=1000' . $query, [
                'x-api-key' => $this->key(self::ANTHROPIC),
                'anthropic-version' => '2023-06-01',
            ]);
            foreach ($page['data'] ?? [] as $model) {
                $models[] = $this->entry([
                    'id' => $model['id'],
                    'name' => $model['display_name'] ?? $model['id'],
                    'type' => 'llm',
                    'author' => 'Anthropic',
                    'context' => $model['max_input_tokens'] ?? null,
                    'vision' => (bool) ($model['capabilities']['image_input']['supported'] ?? true),
                    'tools' => true,
                ]);
            }
            $after = ($page['has_more'] ?? false) ? ($page['last_id'] ?? null) : null;
        } while ($after !== null);

        return $models;
    }

    /** OpenAI and xAI: a bare list of ids, no prices. */
    private function openAiShaped(string $kind): array
    {
        [$url, $author] = $kind === self::XAI
            ? ['https://api.x.ai/v1/models', 'xAI']
            : ['https://api.openai.com/v1/models', 'OpenAI'];
        $models = [];
        foreach ($this->get($url, ['Authorization' => 'Bearer ' . $this->key($kind)])['data'] ?? [] as $model) {
            $modelId = (string) $model['id'];
            $models[] = $this->entry([
                'id' => $modelId,
                'name' => $modelId,
                'type' => $this->typeFromName($modelId),
                'author' => $author,
                'vision' => true,
                'tools' => true,
            ]);
        }

        return $models;
    }

    /** The list says nothing of what a model does; its name does. */
    private function typeFromName(string $modelId): string
    {
        $patterns = ['image' => '/image|dall-e|imagine/i', 'video' => '/video|sora/i', 'embedding' => '/embed/i',
            'audio' => '/tts|whisper|transcri|audio|realtime|speech/i', 'other' => '/moderation/i'];
        foreach ($patterns as $type => $pattern) {
            if (preg_match($pattern, $modelId)) {
                return $type;
            }
        }

        return 'llm';
    }

    private function fal(): array
    {
        $models = [];
        $cursor = null;
        $key = trim((string) $this->falKey);
        $headers = $key !== '' ? ['Authorization' => 'Key ' . $key] : [];
        do {
            $query = $cursor ? '&cursor=' . rawurlencode($cursor) : '';
            $page = $this->get('https://api.fal.ai/v1/models?status=active&limit=100' . $query, $headers);
            foreach ($page['models'] ?? [] as $model) {
                $category = (string) ($model['metadata']['category'] ?? '');
                $models[] = $this->entry([
                    'id' => $model['endpoint_id'],
                    'name' => $model['metadata']['display_name'] ?? $model['endpoint_id'],
                    'type' => $this->falType($category),
                    'description' => $model['metadata']['description'] ?? '',
                ]) + ['category' => $category];
            }
            $cursor = ($page['has_more'] ?? false) ? ($page['next_cursor'] ?? null) : null;
        } while ($cursor !== null);

        return $models;
    }

    private function falType(string $category): string
    {
        return match (true) {
            str_ends_with($category, '-video') || str_starts_with($category, 'video') => 'video',
            str_ends_with($category, '-image') || str_starts_with($category, 'image') => 'image',
            str_contains($category, 'audio') || str_contains($category, 'speech') => 'audio',
            default => 'other',
        };
    }

    /** @param array<string,mixed> $fields */
    private function entry(array $fields): array
    {
        $defaults = ['description' => '', 'author' => null, 'context' => null, 'vision' => false, 'tools' => false];

        return $fields + $defaults + ['input' => null, 'output' => null];
    }

    private function get(string $url, array $headers = []): array
    {
        $request = $this->requests->createRequest('GET', $url)->withHeader('Accept', 'application/json');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->client->sendRequest($request);
        $data = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;
        if (!is_array($data)) {
            throw new ModelCatalogException(self::UNREAD);
        }

        return $data;
    }
}
