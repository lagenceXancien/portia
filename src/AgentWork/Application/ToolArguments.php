<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
/** Deliberately bounded JSON Schema subset for published business tools. */
final class ToolArguments
{
    public static function validate(mixed $value, array $schema, int $depth = 0): void
    {
        if ($depth > 20) { throw new MissionException('tool_arguments_too_deep', 422); }
        $type = $schema['type'] ?? null;
        if (is_array($type)) { if ($value === null && in_array('null', $type, true)) { return; } $type = current(array_diff($type, ['null'])); }
        $valid = match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value), 'integer' => is_int($value), 'number' => (is_float($value) || is_int($value)) && is_finite((float) $value),
            'boolean' => is_bool($value), 'null' => $value === null, null => true,
            default => false,
        };
        if (!$valid || (isset($schema['enum']) && !in_array($value, $schema['enum'], true))) { throw new MissionException('invalid_tool_argument_type', 422); }
        if (is_string($value) && (mb_strlen($value) < ($schema['minLength'] ?? 0) || mb_strlen($value) > ($schema['maxLength'] ?? 100000))) { throw new MissionException('invalid_tool_argument_length', 422); }
        if ((is_int($value) || is_float($value)) && ($value < ($schema['minimum'] ?? -INF) || $value > ($schema['maximum'] ?? INF))) { throw new MissionException('invalid_tool_argument_range', 422); }
        if ($type === 'object') {
            foreach ($schema['required'] ?? [] as $key) { if (!array_key_exists($key, $value)) { throw new MissionException('tool_argument_required:' . $key, 422); } }
            foreach ($value as $key => $entry) {
                if (isset($schema['properties'][$key])) { self::validate($entry, $schema['properties'][$key], $depth + 1); }
                elseif (($schema['additionalProperties'] ?? true) === false) { throw new MissionException('unexpected_tool_argument', 422); }
                elseif (is_array($schema['additionalProperties'] ?? null)) { self::validate($entry, $schema['additionalProperties'], $depth + 1); }
            }
        }
        if ($type === 'array') {
            if (count($value) < ($schema['minItems'] ?? 0) || count($value) > ($schema['maxItems'] ?? 1000)) { throw new MissionException('invalid_tool_array_size', 422); }
            foreach ($value as $entry) { self::validate($entry, $schema['items'] ?? [], $depth + 1); }
        }
    }
}
