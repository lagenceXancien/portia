<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Domain\MissionException;
final class Profile
{
    public static function validate(array $profile): void
    {
        foreach (['input', 'cached_input', 'output', 'cache_write_5m', 'cache_write_1h', 'runtime_second', 'web_search', 'credits_per_usd'] as $rate) {
            $value = $profile['credits'][$rate] ?? null;
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || ($rate === 'credits_per_usd' && $value <= 0)) { throw new MissionException('missing_tariff:' . $rate, 422); }
        }
        if (!in_array($profile['environment']['type'] ?? '', ['anthropic_hosted', 'anthropic_self_hosted'], true)) { throw new MissionException('runtime_environment_not_qualified', 422); }
        $options = $profile['anthropic'] ?? [];
        if (!is_array($options)) { throw new MissionException('invalid_anthropic_profile', 422); }
        // GitHub repositories and operator MCP references read their secrets from .env; removed 27/09, MCP now lives in each workspace's connections.
        foreach (['repositories', 'external_mcp'] as $field) {
            if (!empty($options[$field])) { throw new MissionException('removed_anthropic_option:' . $field, 422); }
        }
        foreach (['agents', 'skills', 'memory_refs'] as $field) {
            if (isset($options[$field]) && (!is_array($options[$field]) || !array_is_list($options[$field]))) { throw new MissionException('invalid_anthropic_list:' . $field, 422); }
        }
        self::modelOptions($options['model_options'] ?? []);
        if (!is_bool($options['persistent_learning'] ?? false) || !is_bool($options['dreams'] ?? false)) { throw new MissionException('invalid_anthropic_profile', 422); }
        if (!empty($options['dreams'])) {
            $rate = $profile['credits']['dream_cache_write'] ?? null;
            if (!is_numeric($rate) || !is_finite((float) $rate) || $rate < 0) { throw new MissionException('missing_tariff:dream_cache_write', 422); }
        }
        if (count($options['skills'] ?? []) > 500) { throw new MissionException('skill_limit', 422); }
        foreach ($profile['native_tools'] ?? [] as $tool) {
            if (($tool['type'] ?? '') !== 'agent_toolset_20260401') { throw new MissionException('business_tools_require_mission_gateway', 422); }
        }
        $agents = $options['agents'] ?? [];
        if (!is_array($agents) || count($agents) > 20) { throw new MissionException('invalid_agent_roster', 422); }
        $advisors = 0;
        foreach ($agents as $agent) {
            if (!is_array($agent) || !in_array($agent['type'] ?? '', ['self', 'advisor', 'specialist'], true)) { throw new MissionException('invalid_agent_roster', 422); }
            if ($agent['type'] === 'self' && array_diff(array_keys($agent), ['type'])) { throw new MissionException('self_agent_inherits_coordinator', 422); }
            foreach (['skills', 'tools'] as $field) { if (isset($agent[$field]) && (!is_array($agent[$field]) || !array_is_list($agent[$field]))) { throw new MissionException('invalid_agent_roster', 422); } }
            if (count($agent['skills'] ?? []) > 500) { throw new MissionException('skill_limit', 422); }
            self::modelOptions($agent['model_options'] ?? []);
            if (($agent['type'] ?? '') === 'advisor') { ++$advisors; if (!empty($agent['model_options']) || !empty($agent['skills']) || !empty($agent['tools']) || !empty($agent['instructions'])) { throw new MissionException('advisor_accepts_model_only', 422); } }
            if (isset($agent['multiagent']) || isset($agent['agents'])) { throw new MissionException('nested_agent_roster_unsupported', 422); }
            if (($agent['type'] ?? '') !== 'self' && !is_string($agent['model'] ?? null)) { throw new MissionException('invalid_agent_model', 422); }
            foreach ($agent['tools'] ?? [] as $name) { if (!isset($profile['tools'][$name])) { throw new MissionException('tool_not_published', 422); } }
        }
        if ($advisors > 1) { throw new MissionException('one_advisor_per_session', 422); }
        foreach ($options['skills'] ?? [] as $skill) {
            if (!in_array($skill['type'] ?? '', ['anthropic', 'custom'], true) || empty($skill['skill_id']) || empty($skill['version']) || $skill['version'] === 'latest') { throw new MissionException('pinned_skill_version_required', 422); }
        }
        foreach ($agents as $agent) {
            foreach ($agent['skills'] ?? [] as $skill) {
                if (!in_array($skill['type'] ?? '', ['anthropic', 'custom'], true) || empty($skill['skill_id']) || empty($skill['version']) || $skill['version'] === 'latest') { throw new MissionException('pinned_skill_version_required', 422); }
            }
        }
        if (!empty($options['resources'])) { throw new MissionException('use_authorized_resource_references', 422); }
        if (count($options['memory_refs'] ?? []) > 8) { throw new MissionException('memory_store_limit', 422); }
        foreach ($options['memory_refs'] ?? [] as $ref) {
            if (!is_string($ref['id'] ?? null) || !in_array($ref['access'] ?? 'read_only', ['read_only', 'read_write'], true)) { throw new MissionException('invalid_memory_reference', 422); }
        }
        $environment = $profile['environment'];
        if (!empty($environment['environment_id']) && !empty($environment['config'])) { throw new MissionException('environment_configuration_requires_new_environment', 422); }
        if ($environment['type'] === 'anthropic_self_hosted' && !preg_match('#^[A-Za-z0-9._:/-]+@sha256:[a-f0-9]{64}$#D', $environment['worker_image'] ?? '')) { throw new MissionException('pinned_worker_image_required', 422); }
        if ($environment['type'] === 'anthropic_self_hosted' && empty($environment['environment_id'])) { throw new MissionException('self_hosted_environment_id_required', 422); }
        if (isset($environment['config']['type']) && $environment['config']['type'] !== ($environment['type'] === 'anthropic_self_hosted' ? 'self_hosted' : 'cloud')) { throw new MissionException('environment_type_mismatch', 422); }
        if (isset($options['outcome'])) {
            $outcome = $options['outcome'];
            if (!is_array($outcome) || trim($outcome['rubric'] ?? '') === '' || !is_int($outcome['max_iterations'] ?? 3) || ($outcome['max_iterations'] ?? 3) < 1 || ($outcome['max_iterations'] ?? 3) > 20) { throw new MissionException('invalid_outcome', 422); }
        }
    }

    /**
     * The model an Agent asks before a difficult choice, when it is stronger than its own: the engine refuses a weaker
     * one, and one as strong costs without adding anything.
     *
     * @param list<array<string,mixed>> $agents
     */
    public static function advisor(array $agents, string $model): ?string
    {
        foreach ($agents as $one) {
            if (($one['type'] ?? '') === 'advisor' && self::strength($one['model']) > self::strength($model)) {
                return $one['model'];
            }
        }

        return null;
    }

    /** Whether it hands parts of its work to others: copies of itself or specialists, not the one it asks. */
    public static function hasHelpers(array $profile): bool
    {
        return array_diff(array_column($profile['anthropic']['agents'] ?? [], 'type'), ['advisor']) !== [];
    }

    /** By its family: an unknown one counts as the strongest, so it gets no advisor. */
    public static function strength(string $model): int
    {
        foreach (['haiku' => 1, 'sonnet' => 2, 'opus' => 3] as $family => $strength) {
            if (str_contains($model, $family)) {
                return $strength;
            }
        }

        return 4;
    }

    /** Whether the Agent has a terminal or can write files, in its own sandbox. */
    public static function writesFiles(array $profile): bool
    {
        foreach ($profile['native_tools'] ?? [] as $set) {
            if (($set['type'] ?? '') !== 'agent_toolset_20260401') {
                continue;
            }
            $default = $set['default_config']['enabled'] ?? true;
            $given = array_column($set['configs'] ?? [], 'enabled', 'name') + ['bash' => $default, 'write' => $default];

            return $given['bash'] || $given['write'];
        }

        return false;
    }

    /**
     * The sandbox's network, which since 07/10 also bounds web_search and web_fetch: closed with
     * no host, they return nothing. An Agent's own list keeps it closed to those sites; an Agent
     * with a web tool and no list gets the open web, its commands then judged by Anthropic (auto).
     */
    public static function networking(array $profile): array
    {
        if (isset($profile['environment']['config']['networking'])) { return $profile['environment']['config']['networking']; }
        return self::searchesWeb($profile) ? ['type' => 'unrestricted'] : ['type' => 'limited', 'allowed_hosts' => [], 'allow_mcp_servers' => true];
    }
    private static function searchesWeb(array $profile): bool
    {
        foreach ($profile['native_tools'] ?? [] as $toolset) {
            if (($toolset['type'] ?? '') !== 'agent_toolset_20260401') { continue; }
            foreach (['web_search', 'web_fetch'] as $name) {
                $config = array_values(array_filter($toolset['configs'] ?? [], fn ($c) => ($c['name'] ?? '') === $name))[0] ?? [];
                if (($config['enabled'] ?? $toolset['default_config']['enabled'] ?? true) === true) { return true; }
            }
        }
        return false;
    }
    private static function modelOptions(mixed $options): void
    {
        if (!is_array($options) || array_diff(array_keys($options), ['effort', 'speed', 'inference_geo'])) { throw new MissionException('invalid_model_options', 422); }
        $effort = $options['effort'] ?? null;
        if (is_array($effort)) { $effort = $effort['type'] ?? ''; }
        if ($effort !== null && !in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true)) { throw new MissionException('invalid_reasoning_effort', 422); }
        if (isset($options['speed']) && !in_array($options['speed'], ['standard', 'fast'], true)) { throw new MissionException('invalid_inference_speed', 422); }
        if (isset($options['inference_geo']) && (!is_string($options['inference_geo']) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $options['inference_geo']))) { throw new MissionException('invalid_inference_region', 422); }
    }
    /** The engine counts a session from its opening: what the conversation spent before this work comes on top. */
    public static function limit(array $mission, int $cents): array
    {
        $amount = self::before($mission) + $cents;

        return ['type' => 'limit', 'max_list_cost' => ['amount' => (string) $amount, 'currency' => 'USD']];
    }

    private static function before(array $mission): int
    {
        return (int) ($mission['payload']['session_base']['usage']['list_cost']['amount'] ?? 0);
    }

    private static function rate(array $mission): float
    {
        $rate = $mission['payload']['configuration']['profile']['credits']['credits_per_usd'] ?? 0;
        if (!is_numeric($rate) || $rate <= 0) {
            throw new MissionException('missing_tariff:credits_per_usd', 422);
        }

        return (float) $rate;
    }

    /** All prior provider attempts and committed business operations: taken from the cap before a session's share. */
    private static function engaged(array $mission): float
    {
        $payload = $mission['payload'];

        return (float) ($payload['budget_prior_provider_credits'] ?? $payload['charged_base'] ?? 0)
            + (float) ($payload['review_credits'] ?? 0)
            + (float) ($payload['tool_committed_credits'] ?? 0);
    }

    /** What the platform gives for a last turn, in cents: a tiny limit must not buy a long one. */
    public static function lastTurn(array $mission): int
    {
        $cap = (float) $mission['payload']['credit_cap'] * 100 / self::rate($mission);

        return (int) max(1, min(20, 2 * $cap));
    }

    /** The most its session may come to, in cents: what it had already cost when the cap pays for nothing more. */
    public static function ceiling(array $mission): int
    {
        try {
            $budget = self::budget($mission);
        } catch (MissionException $e) {
            if ($e->reason !== 'insufficient_credits') {
                throw $e;
            }
            $budget = self::limit($mission, 0);
        }

        return (int) $budget['max_list_cost']['amount'];
    }

    /** The cap that lets a session come to that many cents: budget() read the other way round. */
    public static function capFor(array $mission, int $total): float
    {
        $cents = $total - self::before($mission);

        return self::engaged($mission) + min($cents / 0.75, $cents + 20) * self::rate($mission) / 100;
    }

    public static function budget(array $mission): array
    {
        $rate = self::rate($mission);
        $available = max(0, (float) $mission['payload']['credit_cap'] - self::engaged($mission));
        $cents = $available * 100 / $rate;
        // Claude ne s'arrête qu'après le tour en cours : 374 consommés pour 250 signés (recette t07, 30/09). La
        // session reçoit donc un tour de moins, au plus 20 ¢ ou le quart du reste, et la personne paie toujours au plus son plafond.
        // ponytail: marge fixe ; l'estimer d'après la taille du contexte en cours si des dépassements persistent.
        $cents = (int) floor($cents - min(0.25 * $cents, 20));
        if ($cents < 1) { throw new MissionException('insufficient_credits', 402); }
        return self::limit($mission, $cents);
    }
}
