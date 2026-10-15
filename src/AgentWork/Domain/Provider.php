<?php
declare(strict_types=1);
namespace AgentWork\Domain;

/** Provider identity is part of a published execution snapshot, never inferred from a model name. */
final class Provider
{
    public const OPENAI = 'openai_agents';
    public const ANTHROPIC = 'anthropic_managed_agents';

    public static function profile(array $profile): string
    {
        $provider = $profile['provider'] ?? self::OPENAI;
        if (!in_array($provider, [self::OPENAI, self::ANTHROPIC], true)) {
            throw new MissionException('unsupported_agent_provider', 422);
        }
        return $provider;
    }

    public static function mission(array $mission): string
    {
        $configuration = $mission['payload']['configuration'] ?? [];
        return self::profile(($configuration['profile'] ?? []) + ['provider' => $configuration['provider'] ?? self::OPENAI]);
    }

    public static function label(string $provider): string
    {
        return match ($provider) {
            self::OPENAI => 'OpenAI Agents',
            self::ANTHROPIC => 'Claude Managed Agents',
            default => throw new MissionException('unsupported_agent_provider', 422),
        };
    }

    public static function resourceKey(string $provider, string $id): string
    {
        // Existing OpenAI webhook/session mappings must keep their original keys.
        return $provider === self::OPENAI ? $id : $provider . ':' . $id;
    }
}
