<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
/** Import is explicit: no Codex hook, command or policy is silently dropped. */
final class PluginImport
{
    public static function inspect(array $definition): array
    {
        $skills = []; $unsupported = [];
        if ($definition === []) { return ['complete' => false, 'skills' => [], 'unsupported' => ['empty_plugin_definition']]; }
        foreach ($definition as $key => $value) {
            if (in_array($key, ['integrity', 'description', 'name', 'version', 'provider'], true)) { continue; }
            if ($key === 'reference' || $key === 'skills') {
                if (!is_array($value)) { $unsupported[] = 'invalid_skills'; continue; }
                foreach ($key === 'reference' ? [$value] : $value as $skill) {
                    if (!is_array($skill) || !in_array($skill['type'] ?? '', ['custom', 'anthropic'], true) || !is_string($skill['skill_id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $skill['skill_id']) || !is_scalar($skill['version'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/D', (string) $skill['version']) || $skill['version'] === 'latest') { $unsupported[] = 'skill_requires_anthropic_upload_and_pinned_version'; }
                    else { $skills[] = $skill; }
                }
            } elseif ($key === 'mcp') {
                // MCP servers are workspace connections now (Settings › Connectors), not plugin content.
                $unsupported[] = 'mcp_requires_workspace_connection';
            } else { $unsupported[] = $key . '_requires_adaptation'; }
        }
        if ($skills === [] && $unsupported === []) { $unsupported[] = 'empty_plugin_definition'; }
        return ['complete' => $unsupported === [], 'skills' => $skills, 'unsupported' => array_values(array_unique($unsupported))];
    }
}
