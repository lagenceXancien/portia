<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure;

use AgentWork\Domain\MissionException;

/** Operator-owned configuration. Never accepts provider credentials or network policy from a mission prompt. */
final class RuntimeProfile
{
    /** Deux étapes, toutes deux contre le vrai fournisseur : la recette qualifie, la production sert. */
    public const STAGES = ['recette', 'production'];

    private array $config;
    private ?string $path = null;
    public function __construct(?array $config = null, private ?\AgentWork\Infrastructure\Persistence\MissionStore $records = null)
    {
        if ($config === null) {
            $path = (string) env('AGENT_WORK_PROFILE', '');
            $this->path = $path !== '' ? $path : null;
            $config = $this->readFile($path);
        }
        $this->config = $config;
    }
    public function enabled(string $workspace): bool
    {
        if ($this->path !== null) {
            $this->config = $this->readFile($this->path);
        }
        return $this->get('enabled', false) === true
            && in_array($workspace, (array) $this->get('workspace_ids', []), true)
            && !in_array($workspace, (array) $this->get('stopped_workspace_ids', []), true);
    }
    public function admit(string $workspace): void
    {
        if (!$this->enabled($workspace)) { throw new MissionException('missions_disabled', 403); }
        if (!in_array($this->get('stage', ''), self::STAGES, true)) { throw new MissionException('runtime_stage_required'); }
        foreach (['worker_concurrency', 'poll_seconds', 'max_mission_seconds'] as $key) {
            if (!is_int($this->get($key)) || $this->get($key) < 1) { throw new MissionException('runtime_parameter_required:' . $key); }
        }
        if ($this->get('stage') === 'production') { $this->assertProductionReady(); }
    }
    /** La production n'ouvre qu'avec la qualification et la préparation prouvées dans le fichier du serveur. */
    private function assertProductionReady(): void
    {
        foreach (['concurrency', 'queue_latency', 'recovery_rate', 'mission_cost'] as $key) {
            $e = $this->config['qualification'][$key] ?? [];
            if (($e['passed'] ?? false) !== true || empty($e['evidence']) || !isset($e['measured'], $e['acceptance'])) {
                throw new MissionException('production_qualification_required:' . $key);
            }
        }
        foreach (['account_access', 'model_tools', 'critical_paths', 'privacy_eligibility', 'backup_restore'] as $key) {
            $e = $this->config['readiness'][$key] ?? [];
            if (($e['passed'] ?? false) !== true || empty($e['evidence'])) { throw new MissionException('production_readiness_required:' . $key); }
        }
    }
    public function baseRetention(): array { return $this->config['retention'] ?? []; }
    public function get(string $key, mixed $default = null): mixed
    {
        if ($key === 'retention' && $this->records) {
            $pointer = $this->records->byKey('retention_current', 'platform', 'current');
            if (!empty($pointer['payload']['policy_id'])) { return $this->records->get($pointer['payload']['policy_id'], 'platform')['payload']['policy']; }
        }
        // Ce que l'administrateur règle depuis l'écran passe devant le fichier (26/09).
        if (in_array($key, self::ADJUSTABLE, true) && $this->records) {
            $value = $this->records->byKey('runtime_setting', 'platform', $key)['payload']['value'] ?? null;
            if (is_int($value) && $value >= 0) { return $value; }
        }
        if (in_array($key, self::SETTINGS, true) && $this->records) {
            // Lu dès le démarrage (menu) : pendant l'installation, la table n'existe pas encore.
            try { $payload = $this->records->byKey('runtime_setting', 'platform', $key)['payload'] ?? []; }
            catch (\Doctrine\DBAL\Exception\TableNotFoundException) { $payload = []; }
            if (array_key_exists('value', $payload)) { return $payload['value']; }
        }
        return $this->config[$key] ?? self::DEFAULTS[$key] ?? $default;
    }
    /**
     * Activation, étape et espaces : réglés dans « Infrastructure des agents »,
     * ils passent devant le fichier du serveur (27/09). Plus rien à éditer sur
     * le serveur pour ouvrir les Agents à un espace.
     */
    public const SETTINGS = ['stage', 'enabled', 'workspace_ids', 'stopped_workspace_ids', 'client_base'];
    /** Sans fichier AGENT_WORK_PROFILE, un serveur neuf part de ces valeurs. */
    private const DEFAULTS = ['worker_concurrency' => 2, 'poll_seconds' => 5, 'max_mission_seconds' => 900];
    public function configure(string $key, mixed $value, string $owner): void
    {
        if (!in_array($key, self::SETTINGS, true) || !$this->records) { throw new MissionException('runtime_setting_not_adjustable', 422); }
        $valid = match ($key) {
            'enabled' => is_bool($value),
            'stage' => in_array($value, self::STAGES, true),
            // The base the workspaces' own Agents run on, per engine (14/11): an environment and its resources.
            'client_base' => self::validBase($value),
            default => is_array($value) && array_is_list($value) && count($value) <= 1000
                && array_filter($value, fn ($id) => !is_string($id) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $id)) === [],
        };
        if (!$valid) { throw new MissionException('invalid_runtime_setting', 422); }
        if (is_array($value) && $key !== 'client_base') { $value = array_values(array_unique(array_map('strtolower', $value))); }
        if ($key === 'stage' && $value === 'production') { $this->assertProductionReady(); }
        $this->store($key, $value, $owner);
    }
    /** provider => {environment, resources}; an engine left out offers no Agent made from scratch. */
    private static function validBase(mixed $value): bool
    {
        if (!is_array($value) || count($value) > 4) { return false; }
        foreach ($value as $provider => $base) {
            if (!in_array($provider, [\AgentWork\Domain\Provider::OPENAI, \AgentWork\Domain\Provider::ANTHROPIC], true) || !is_array($base)
                || !is_string($base['environment'] ?? null) || !is_array($base['resources'] ?? [])
                || count($base['resources'] ?? []) > 100 || array_filter($base['resources'] ?? [], static fn ($id) => !is_string($id)) !== []) {
                return false;
            }
        }
        return true;
    }
    private function store(string $key, mixed $value, string $owner): void
    {
        $row = $this->records->create('runtime_setting', 'platform', $owner, $key, ['value' => $value], null, 'active');
        if (($row['payload']['value'] ?? null) !== $value) { $row['payload']['value'] = $value; $this->records->save($row); }
    }
    /** Réglages que l'administrateur change sans toucher au fichier du serveur ; 0 : pas de limite. */
    public const ADJUSTABLE = ['max_concurrent_missions', 'max_concurrent_workspace_missions', 'max_mission_seconds'];
    public const WORKSPACE_SLOTS = 3;
    /**
     * Les places pour travailler : sur la plateforme (sans limite tant que l'administrateur
     * n'en fixe pas), puis par espace (3 sans réglage). null : pas de limite à ce niveau.
     *
     * @return array{0: ?int, 1: ?int} plateforme, espace
     */
    public function slots(): array
    {
        $platform = $this->records?->byKey('runtime_setting', 'platform', 'max_concurrent_missions')['payload']['value'] ?? null;
        $workspace = (int) $this->get('max_concurrent_workspace_missions', self::WORKSPACE_SLOTS);
        return [is_int($platform) && $platform > 0 ? $platform : null, $workspace > 0 ? $workspace : null];
    }
    public function adjust(string $key, int $value, string $owner): void
    {
        if (!in_array($key, self::ADJUSTABLE, true) || !$this->records) { throw new MissionException('runtime_setting_not_adjustable', 422); }
        if ($value < 0 || $value > 10000) {
            // Une durée se compte en secondes : d'une minute à une journée, jamais « sans limite ».
            if ($key !== 'max_mission_seconds' || $value > 86400) { throw new MissionException('invalid_runtime_setting', 422); }
        }
        if ($key === 'max_mission_seconds' && $value < 60) { throw new MissionException('invalid_runtime_setting', 422); }
        $this->store($key, $value, $owner);
    }
    public function model(string $name): array
    {
        $profile = $this->config['models'][$name] ?? null;
        if ($this->records) {
            foreach ($this->records->all('runtime_profile', 'platform') as $published) {
                if (($published['payload']['model'] ?? '') === $name && $published['status'] === 'published') { $profile = $published['payload']['profile']; break; }
            }
        }
        if (!is_array($profile) || ($profile['qualified'] ?? false) !== true) { throw new MissionException('model_not_qualified', 422); }
        $proof = $profile['qualification'] ?? [];
        // Une preuve ne vaut que réelle, réussie, documentée, et sur cette
        // combinaison exacte. Un ancien profil « simulé » ne qualifie rien.
        if (isset($profile['qualification']) || in_array($this->config['stage'] ?? '', ['recette', 'production'], true)) {
            if (($proof['kind'] ?? 'real') !== 'real' || ($proof['passed'] ?? false) !== true || empty($proof['evidence']) || ($proof['fingerprint'] ?? '') !== self::combination($name, $profile)) {
                throw new MissionException('model_combination_not_qualified', 422);
            }
        }
        foreach ((\AgentWork\Domain\Provider::profile($profile) === \AgentWork\Domain\Provider::ANTHROPIC ? ['input', 'cached_input', 'output', 'web_search'] : ['input', 'cached_input', 'output', 'sandbox', 'web_search']) as $rate) {
            if (!isset($profile['credits'][$rate]) || !is_numeric($profile['credits'][$rate]) || !is_finite((float) $profile['credits'][$rate]) || $profile['credits'][$rate] < 0) {
                throw new MissionException('missing_tariff:' . $rate, 422);
            }
        }
        foreach ($profile['tools'] ?? [] as $tool) {
            if (!is_array($tool) || !isset($tool['credits']) || !is_numeric($tool['credits']) || !is_finite((float) $tool['credits']) || $tool['credits'] < 0) { throw new MissionException('missing_tool_tariff', 422); }
            if (!is_array($tool['parameters'] ?? null) || ($tool['parameters']['type'] ?? '') !== 'object' || empty($tool['description'])) { throw new MissionException('invalid_published_tool_schema', 422); }
        }
        $window = $profile['context_window'] ?? null;
        if ($window !== null && (!is_int($window) || $window < 1000)) { throw new MissionException('invalid_context_window', 422); }
        foreach ($profile['native_tools'] ?? [] as $tool) {
            if (!is_array($tool) || !is_string($tool['type'] ?? null)) { throw new MissionException('invalid_native_tool', 422); }
            if (in_array($tool['type'], ['mcp', 'function'], true)) { throw new MissionException('business_tools_require_mission_gateway', 422); }
            if ($tool['type'] === 'web_search' && isset($tool['allowed_domains'])) {
                $domains = $tool['allowed_domains'];
                if (!is_array($domains) || $domains === [] || count($domains) > 100 || array_filter($domains, fn ($d) => !is_string($d) || trim($d) === '')) { throw new MissionException('invalid_native_tool', 422); }
            }
        }
        if (\AgentWork\Domain\Provider::profile($profile) === \AgentWork\Domain\Provider::ANTHROPIC) {
            \AgentWork\Infrastructure\Anthropic\Profile::validate($profile);
        } else { self::validateAgentOptions($profile); }
        return $profile;
    }
    /**
     * Les réglages de l'objet `agent` que le fournisseur accepte à côté du
     * modèle : effort et résumé de raisonnement, longueur des réponses,
     * sous-agents. Une valeur qu'il refuserait ferait échouer chaque demande
     * à sa création ; elle est refusée ici, à la publication.
     */
    private static function validateAgentOptions(array $profile): void
    {
        $effort = $profile['reasoning']['effort'] ?? null;
        if ($effort !== null && !in_array($effort, ['low', 'medium', 'high'], true)) { throw new MissionException('invalid_reasoning_effort', 422); }
        $summary = $profile['reasoning']['summary'] ?? null;
        if ($summary !== null && !in_array($summary, ['auto', 'concise', 'detailed'], true)) { throw new MissionException('invalid_reasoning_summary', 422); }
        $verbosity = $profile['text']['verbosity'] ?? null;
        if ($verbosity !== null && !in_array($verbosity, ['low', 'medium', 'high'], true)) { throw new MissionException('invalid_text_verbosity', 422); }
        $multi = $profile['multi_agent'] ?? null;
        if ($multi === null) { return; }
        $max = is_array($multi) ? ($multi['max_concurrent_subagents'] ?? null) : null;
        if (!is_array($multi) || !is_bool($multi['enabled'] ?? null) || ($max !== null && (!is_int($max) || $max < 1))) { throw new MissionException('invalid_multi_agent', 422); }
    }
    public function unavailableModels(): array
    {
        $result = [];
        foreach (array_keys($this->config['models'] ?? []) as $name) {
            try { $this->model($name); } catch (MissionException $error) { $result[] = ['model' => $name, 'reason' => $error->reason]; }
        }
        return $result;
    }
    public static function combination(string $model, array $profile): string
    {
        unset($profile['qualification'], $profile['capability_evidence'], $profile['credits'], $profile['qualified']);
        return \AgentWork\Infrastructure\Persistence\MissionStore::fingerprint(['model' => $model, 'profile' => $profile]);
    }
    public function catalogue(): array
    {
        $result = [];
        $names = array_keys($this->config['models'] ?? []);
        if ($this->records) { foreach ($this->records->all('runtime_profile', 'platform') as $row) { if ($row['status'] === 'published') { $names[] = $row['payload']['model']; } } }
        foreach (array_unique($names) as $model) {
            try { $this->model($model); $result[] = $model; } catch (MissionException) {}
        }
        return $result;
    }
    private function readFile(string $path): array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) { return []; }
        try { $value = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR); return is_array($value) ? $value : []; }
        catch (\JsonException) { return []; }
    }
}
