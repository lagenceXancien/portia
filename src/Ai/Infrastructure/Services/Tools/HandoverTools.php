<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/**
 * The tools that hand a chat turn over rather than do the work: to an Agent, to a routine, or back to the person
 * with a question. When the chat reaches its cap of tool rounds, these stay for its last request (agent-08, 02/10:
 * it read eight connectors for a note « selon notre charte », then, every tool withdrawn, could only fall silent).
 */
final class HandoverTools
{
    public const NAMES = ['call_agent', 'schedule_agent', 'ask_questions'];

    /** A tool definition's or a tool call's name, whatever the provider's shape (`function.name` or `name`). */
    public static function name(mixed $tool): string
    {
        $value = is_array($tool) ? $tool : json_decode((string) json_encode($tool), true);
        return (string) ($value['function']['name'] ?? $value['name'] ?? '');
    }

    /** @param list<mixed> $tools @return list<mixed> the hand-over tools among them */
    public static function keep(array $tools): array
    {
        return array_values(array_filter($tools, fn ($tool) => in_array(self::name($tool), self::NAMES, true)));
    }

    /** @param array<mixed> $calls Whether every call asked for is a hand-over. */
    public static function only(array $calls): bool
    {
        return $calls !== [] && array_filter($calls, fn ($call) => !in_array(self::name($call), self::NAMES, true)) === [];
    }
}
