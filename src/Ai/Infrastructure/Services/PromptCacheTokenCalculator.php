<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

/**
 * Computes billable input tokens accounting for prompt-cache reads and writes
 * across providers.
 *
 * Provider billing semantics differ:
 * - Anthropic direct (`/v1/messages`): `input_tokens` holds ONLY uncached input
 *   tokens; `cache_read_input_tokens` and `cache_creation_input_tokens` are
 *   reported separately.
 * - OpenAI & xAI Responses (`/v1/responses`) and OpenRouter (`/chat/completions`):
 *   `input_tokens` / `prompt_tokens` INCLUDE cached tokens, with cached counts
 *   nested in `input_tokens_details.cached_tokens` / `prompt_tokens_details`.
 */
final class PromptCacheTokenCalculator
{
    public const DEFAULT_READ_RATIO = 0.1;
    public const XAI_READ_RATIO = 0.25;
    public const ANTHROPIC_WRITE_RATIO = 1.25;

    public function billableForAnthropic(object $usage): float
    {
        $uncached = max(0.0, (float) ($usage->input_tokens ?? 0));
        $cacheRead = max(0.0, (float) ($usage->cache_read_input_tokens ?? 0));
        $cacheCreation = max(0.0, (float) ($usage->cache_creation_input_tokens ?? 0));

        return $uncached
            + ($cacheRead * self::DEFAULT_READ_RATIO)
            + ($cacheCreation * self::ANTHROPIC_WRITE_RATIO);
    }

    public function billableForOpenAiResponses(
        object $usage,
        float $readRatio = self::DEFAULT_READ_RATIO,
    ): float {
        $totalInput = max(0.0, (float) ($usage->input_tokens ?? 0));
        $details = $usage->input_tokens_details ?? null;
        $cached = is_object($details)
            ? max(0.0, (float) ($details->cached_tokens ?? 0))
            : 0.0;

        return max(0.0, $totalInput - $cached) + ($cached * $readRatio);
    }

    public function billableForXAiResponses(object $usage): float
    {
        return $this->billableForOpenAiResponses($usage, self::XAI_READ_RATIO);
    }

    public function billableForOpenRouter(object $usage, string $providerModel): float
    {
        $prompt = max(0.0, (float) ($usage->prompt_tokens ?? 0));
        $details = $usage->prompt_tokens_details ?? null;
        $cached = is_object($details)
            ? max(0.0, (float) ($details->cached_tokens ?? 0))
            : 0.0;
        $written = is_object($details)
            ? max(0.0, (float) ($details->cache_write_tokens ?? 0))
            : 0.0;

        $readRatio = str_starts_with($providerModel, 'x-ai/')
            ? self::XAI_READ_RATIO
            : self::DEFAULT_READ_RATIO;
        $writeRatio = str_starts_with($providerModel, 'anthropic/')
            ? self::ANTHROPIC_WRITE_RATIO
            : 1.0;

        return max(0.0, $prompt - $cached - $written)
            + ($cached * $readRatio)
            + ($written * $writeRatio);
    }
}
