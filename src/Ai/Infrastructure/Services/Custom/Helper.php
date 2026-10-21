<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Domain\ValueObjects\Model;

class Helper
{
    /**
     * Recursively searches for a 'usage' property in the given object and its 
     * nested properties.
     * 
     * Different LLM providers may return usage statistics in different locations
     * within their response objects. For example:
     * - Standard location: response->usage
     * - Groq: response->x_groq->usage
     * - Other providers might nest it differently
     * 
     * This method provides a flexible way to find the usage object regardless
     * of where it's nested in the response structure.
     *
     * @param object $item The object to search through
     * @return object|null Returns the usage object if found, null otherwise
     */
    public function findUsageObject(object $item): ?object
    {
        // If this object has a 'usage' property
        if (isset($item->usage)) {
            return $item->usage;
        }

        // Recursively search through all object properties
        foreach (get_object_vars($item) as $property) {
            if (is_object($property)) {
                $usage = $this->findUsageObject($property);
                if ($usage !== null) {
                    return $usage;
                }
            }
        }

        return null;
    }

    /**
     * The input tokens to bill, counting cached ones at their price: a cache read costs a
     * tenth of an input token at Anthropic, OpenAI and Google, a quarter at xAI; a cache
     * write, a quarter more at Anthropic.
     * ponytail: ratios per provider family, not per model; read OpenRouter's per-model
     * cache prices if a model strays from its family.
     */
    public function billableInputTokens(object $usage, string $providerModel): float
    {
        $prompt = (float) ($usage->prompt_tokens ?? 0);
        $details = $usage->prompt_tokens_details ?? null;
        $cached = (float) ($details->cached_tokens ?? 0);
        $written = (float) ($details->cache_write_tokens ?? 0);
        $readRatio = str_starts_with($providerModel, 'x-ai/') ? 0.25 : 0.1;
        $writeRatio = str_starts_with($providerModel, 'anthropic/') ? 1.25 : 1.0;

        return max(0.0, $prompt - $cached - $written) + $cached * $readRatio + $written * $writeRatio;
    }

    public function resolveModelName(Model $model, ?array $config = null): string
    {
        $providerModel = $config['config']['openrouter_model'] ?? null;
        if (is_string($providerModel) && trim($providerModel) !== '') {
            return trim($providerModel);
        }

        if (str_starts_with($model->value, 'openrouter/')) {
            return substr($model->value, strlen('openrouter/'));
        }

        return str_contains($model->value, '/')
            ? explode('/', $model->value, 2)[1]
            : $model->value;
    }

    public function prepareChatCompletionsBody(
        Model $model,
        array $body,
        ?array $config = null
    ): array {
        $body['model'] = $this->resolveModelName($model, $config);

        // Claude keeps a prompt cached only where asked (OpenAI and Gemini cache on their own). One breakpoint on the
        // system prompt caches it with the tools sent before it; a re-read costs a tenth (15/10: 111 000 tokens re-paid
        // on every message of a conversation).
        if (str_starts_with($body['model'], 'anthropic/')) {
            foreach ($body['messages'] ?? [] as $i => $entry) {
                $content = $entry['content'] ?? null;
                if (($entry['role'] ?? null) === 'system' && is_string($content) && $content !== '') {
                    $body['messages'][$i]['content'] = [
                        ['type' => 'text', 'text' => $content, 'cache_control' => ['type' => 'ephemeral']],
                    ];
                    break;
                }
            }
        }

        // The provider the admin named goes first, others stay as fallbacks (15/10: the admin saved it, nothing sent it).
        $provider = $this->optionalString($config['config']['provider'] ?? null);
        if ($provider !== null && str_starts_with($model->value, 'openrouter/') && !isset($body['provider'])) {
            $body['provider'] = ['order' => [$provider], 'allow_fallbacks' => true];
        }

        $plugin = $this->buildFusionPlugin($config['config'] ?? []);
        if ($plugin !== null) {
            $body['plugins'] = array_values($body['plugins'] ?? []);
            $body['plugins'][] = $plugin;
        }

        return $body;
    }

    private function buildFusionPlugin(array $config): ?array
    {
        $preset = $this->optionalString($config['fusion_preset'] ?? null);
        $analysisModels = $this->modelList($config['fusion_analysis_models'] ?? []);
        $judgeModel = $this->optionalString($config['fusion_judge_model'] ?? null);
        $maxToolCalls = $this->maxToolCalls($config['fusion_max_tool_calls'] ?? null);

        if (
            $preset === null
            && $analysisModels === []
            && $judgeModel === null
            && $maxToolCalls === null
        ) {
            return null;
        }

        $plugin = [
            'id' => 'fusion',
        ];

        if ($analysisModels !== [] || $judgeModel !== null) {
            if ($analysisModels !== []) {
                $plugin['analysis_models'] = $analysisModels;
            }

            if ($judgeModel !== null) {
                $plugin['model'] = $judgeModel;
            }
        } elseif ($preset !== null) {
            $plugin['preset'] = $preset;
        }

        if ($maxToolCalls !== null) {
            $plugin['max_tool_calls'] = $maxToolCalls;
        }

        return $plugin;
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<int,string>
     */
    private function modelList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $models = [];
        foreach ($value as $model) {
            $model = $this->optionalString($model);
            if ($model !== null) {
                $models[$model] = $model;
            }
        }

        return array_slice(array_values($models), 0, 8);
    }

    private function maxToolCalls(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            return null;
        }

        return max(1, min(16, (int) $value));
    }
}
