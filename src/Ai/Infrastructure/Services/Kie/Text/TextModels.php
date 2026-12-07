<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

/**
 * The OpenRouter models kie.ai also serves (06/12), and how: which of our own
 * provider services speaks its API, kie.ai's name for it, and the direct card
 * whose settings (reasoning, output length) the request takes.
 * GPT 6 Luna is retired at kie.ai (410) and Claude Fable 5.1 absent: both stay on OpenRouter.
 */
final class TextModels
{
    private const MODELS = [
        'anthropic/claude-opus-5.5' => ['anthropic', 'claude-opus-5-5', 'claude-opus-5-5'],
        'anthropic/claude-sonnet-5.5' => ['anthropic', 'claude-sonnet-5-5', 'claude-sonnet-5-5'],
        'anthropic/claude-haiku-5.5' => ['anthropic', 'claude-haiku-5-5', null],
        'openai/gpt-6.1-sol' => ['openai', 'gpt-6-1-sol', 'gpt-6.1-sol'],
        'x-ai/grok-4.7' => ['xai', 'grok-4-7', 'grok-4.7'],
    ];

    /** @return array{api:string,kie:string,card:?string}|null */
    public static function find(string $modelKey): ?array
    {
        $entry = self::MODELS[preg_replace('#^openrouter/#', '', $modelKey)] ?? null;

        return $entry === null ? null : ['api' => $entry[0], 'kie' => $entry[1], 'card' => $entry[2]];
    }
}
