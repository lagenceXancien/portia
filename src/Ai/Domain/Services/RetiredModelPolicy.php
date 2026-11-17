<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

/** Retraits confirmés au 2026-09-06 ; sources dans docs/audit-retrait-modeles-2026-09-06.md. Pika 2.2 et Veo 3.1 Lite : fal.ai, 2026-11-17. */
final class RetiredModelPolicy
{
    public const KEYS = [
        'grok-4-1-fast-reasoning',
        'grok-4-1-fast-non-reasoning',
        'grok-4-fast-reasoning',
        'grok-4-fast-non-reasoning',
        'grok-4-0709',
        'grok-code-fast-1',
        'grok-3',
        'grok-imagine-image-pro',
        'gemini-3-pro-preview',
        'gemini-3.1-flash-lite-preview',
        'gemini-2.5-pro-preview-05-06',
        'gemini-2.5-pro-preview-03-25',
        'gemini-2.5-pro-preview-06-05',
        'gemini-2.5-flash-preview-05-20',
        'sora-2',
        'sora-2-pro',
        'gpt-image-1',
        'gpt-image-1-mini',
        'gpt-image-1.5',
        'o4-mini',
        'o3-mini',
        'o1',
        'o1-mini',
        'o1-preview',
        'gpt-4.5-preview',
        'gpt-4.1-nano',
        'gpt-4-turbo',
        'gpt-4-turbo-preview',
        'gpt-4',
        'gpt-3.5-turbo',
        'dall-e-2',
        'dall-e-3',
        'claude-sonnet-4-0',
        'claude-sonnet-4-20250514',
        'claude-opus-4-0',
        'claude-opus-4-20250514',
        'claude-opus-4-1',
        'claude-opus-4-1-20250805',
        'claude-3-7-sonnet-latest',
        'claude-3-7-sonnet-20250219',
        'claude-3-5-sonnet-latest',
        'claude-3-5-sonnet-20241022',
        'claude-3-5-sonnet-20240620',
        'claude-3-5-haiku-latest',
        'claude-3-5-haiku-20241022',
        'claude-3-haiku-20240307',
        'claude-3-sonnet-20240229',
        'claude-3-opus-20240229',
        'eleven_multilingual_v1',
        'eleven_monolingual_v1',
        'sd3-large',
        'sd3-large-turbo',
        'sd3-medium',
        'simba-english',
        'simba-multilingual',
        'luma/ray-2',
        'luma/ray-flash-2',
        'decart/lucy-14b',
        'fal-ai/imagen3',
        'fal-ai/imagen3/fast',
        'fal-ai/veo2',
        'fal-ai/veo3',
        'fal-ai/veo3/fast',
        'fal-ai/pika/v2.2',
        'fal-ai/veo3.1/lite',
    ];

    public static function isRetired(?string $key): bool
    {
        $key = trim($key ?? '', " /\t\n\r");
        if (str_starts_with($key, 'openrouter/')) {
            $key = substr($key, strlen('openrouter/'));
        }
        foreach (['openai/', 'anthropic/', 'x-ai/', 'google/'] as $prefix) {
            if (str_starts_with($key, $prefix)) {
                $key = substr($key, strlen($prefix));
                break;
            }
        }
        foreach (self::KEYS as $retired) {
            if (str_starts_with($key, $retired . '/')) {
                return true;
            }
        }
        $undated = preg_replace('/-(?:\d{4}-?\d{2}-?\d{2}|\d{4})$/', '', $key);
        return in_array($key, self::KEYS, true)
            || in_array($undated, self::KEYS, true);
    }

    /** Preserve historical resources; only executable configuration is cleaned. */
    public static function cleanConfiguration(array $data): array
    {
        $list = array_is_list($data);
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isRetired($key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::cleanConfiguration($value);
            } elseif (is_string($value) && self::isRetired($value)) {
                if ($list) {
                    unset($data[$key]);
                } elseif (in_array($key, ['model', 'model_key', 'default_model', 'modelKey'], true)) {
                    // No silent model substitution on an existing configuration.
                    $data[$key] = '';
                }
            }
        }
        return $list ? array_values($data) : $data;
    }

    public static function isRetiredCard(array $model): bool
    {
        if (self::isRetired((string) ($model['key'] ?? '')) || ($model['attributes']['deprecated'] ?? false) === true) {
            return true;
        }
        return self::hasRetiredRoute($model['config'] ?? []);
    }

    private static function hasRetiredRoute(array $config): bool
    {
        foreach ($config as $key => $value) {
            if (is_array($value) && self::hasRetiredRoute($value)) {
                return true;
            }
            if (is_string($value)
                && (str_starts_with((string) $key, 'endpoint') || in_array($key, ['model', 'openrouter_model'], true))
                && self::isRetired($value)) {
                return true;
            }
        }
        return false;
    }

    public static function cleanDirectory(array $directory): array
    {
        foreach ($directory as &$service) {
            $service['models'] = array_values(array_filter(
                $service['models'] ?? [],
                static fn(array $model): bool => !self::isRetiredCard($model),
            ));
        }
        unset($service);
        return $directory;
    }
}
