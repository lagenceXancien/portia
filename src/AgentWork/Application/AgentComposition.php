<?php
declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Only server-owned, versioned catalogue references can alter an execution profile. */
final class AgentComposition
{
    private const PATHS = [
        'native_tool' => ['native_tools'], 'skill' => ['anthropic', 'skills'],
        'collaborator' => ['anthropic', 'agents'], 'memory' => ['anthropic', 'memory_refs'],
        'plugin' => ['environment', 'plugins'],
    ];

    /**
     * What an Agent may add to its model's qualified profile. The engine must then
     * accept the exact composition when the Agent is saved (AgentDefinitions, decided 27/09).
     */
    public const ADDABLE = ['skill', 'collaborator'];

    public function __construct(private RuntimeProfile $runtime, private MissionStore $store, private ?AgentMemories $memories = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}

    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }

    /** Internal catalogue retains provider definitions; public projection never exposes credentials. */
    public function resources(?WorkspaceEntity $workspace = null, ?UserEntity $user = null): array
    {
        $resources = [];
        foreach ($this->runtime->catalogue() as $model) {
            $profile = $this->runtime->model($model);
            $provider = Provider::profile($profile);
            foreach (self::PATHS as $kind => $path) {
                // OpenAI skills live on its environment, not in Anthropic options.
                if ($kind === 'skill' && $provider !== Provider::ANTHROPIC) { $path = ['environment', 'skills']; }
                $values = $profile;
                foreach ($path as $part) { $values = $values[$part] ?? []; }
                foreach ($values as $value) {
                    if (!is_array($value)) { continue; }
                    $id = $kind . ':' . MissionStore::fingerprint([$provider, $value]);
                    $resources[$id] ??= ['id' => $id, 'kind' => $kind, 'provider' => $provider, 'models' => [], 'value' => $value,
                        'label' => $value['label'] ?? $value['name'] ?? $value['skill_id'] ?? $value['type'] ?? $kind,
                        'description' => $value['description'] ?? '', 'version' => $value['version'] ?? substr(MissionStore::fingerprint($value), 0, 8)];
                    $resources[$id]['models'][] = $model;
                }
            }
            {
                $value = $profile['environment'] ?? ['type' => 'none'];
                $id = 'environment:' . MissionStore::fingerprint([$provider, $value]);
                $resources[$id] ??= ['id' => $id, 'kind' => 'environment', 'provider' => $provider, 'models' => [], 'value' => $value,
                    'label' => $value['label'] ?? $this->text(match ($value['type'] ?? '') { 'anthropic_self_hosted' => 'Self-hosted environment', 'none' => 'No file environment', default => 'Hosted environment' }),
                    'description' => '', 'version' => substr(MissionStore::fingerprint($value), 0, 8)];
                $resources[$id]['models'][] = $model;
            }
        }
        $rows = iterator_to_array($this->store->all('agent_resource', 'platform'), false);
        // The version that replaced each one, so that an Agent can be offered the newer skill.
        $successors = [];
        foreach ($rows as $row) { if (!empty($row['payload']['previous_version_id']) && $row['status'] === 'published') { $successors[$row['payload']['previous_version_id']] = $row['id']; } }
        foreach ($rows as $row) {
            $p = $row['payload'];
            if ($row['status'] !== 'published'
                || (!$workspace && !empty($p['workspace_ids']))
                || ($workspace && !empty($p['workspace_ids']) && !in_array((string) $workspace->getId(), $p['workspace_ids'], true))) { continue; }
            // An uploaded skill carries one pinned reference per engine: one entry each.
            $variants = $p['provider'] === AgentManagedResources::ALL
                ? ($p['definition']['targets'] ?? [])
                : [$p['provider'] => $p['definition']];
            foreach ($variants as $provider => $value) {
                // A specialist carries its name to the engine, where the coordinator chooses by it.
                if ($p['kind'] === 'collaborator' && ($value['type'] ?? '') === 'specialist') { $value += ['name' => $p['name']]; }
                $id = 'managed:' . $row['id'] . ($p['provider'] === AgentManagedResources::ALL ? '@' . $provider : '');
                $resources[$id] = ['id' => $id, 'kind' => $p['kind'], 'provider' => $provider, 'models' => [],
                    'value' => $value, 'label' => $p['name'], 'description' => $p['description'], 'version' => $p['version'], 'managed_id' => $row['id']]
                    + (isset($successors[$row['id']]) ? ['replaced_by' => 'managed:' . $successors[$row['id']] . ($p['provider'] === AgentManagedResources::ALL ? '@' . $provider : '')] : []);
            }
        }
        if ($workspace && $user && $this->memories) {
            $visible = $this->memories->visible($workspace, $user);
            $ids = array_column($visible, 'id');
            $resources = array_filter($resources, fn ($r) => $r['kind'] !== 'memory' || in_array($r['value']['id'] ?? '', $ids, true));
            foreach ($visible as $memory) {
                if ($memory['status'] !== 'active' || $memory['expires_at'] <= time()) { continue; }
                $resources['memory:' . $memory['id']] = ['id' => 'memory:' . $memory['id'], 'kind' => 'memory', 'provider' => Provider::ANTHROPIC,
                    'models' => [], 'value' => ['id' => $memory['id'], 'access' => 'read_only'], 'label' => $memory['name'], 'description' => $memory['scope'],
                    'version' => 'active', 'can_edit' => $memory['can_edit']];
            }
        }
        // Skills attached only to a specialist must also be selectable by reference.
        foreach ($resources as $resource) {
            if ($resource['kind'] !== 'collaborator') { continue; }
            foreach ($resource['value']['skills'] ?? [] as $skill) {
                $id = 'skill:' . MissionStore::fingerprint([$resource['provider'], $skill]);
                $resources[$id] ??= ['id' => $id, 'kind' => 'skill', 'provider' => $resource['provider'], 'models' => [],
                    'value' => $skill, 'label' => $skill['skill_id'] ?? 'Skill', 'description' => '', 'version' => $skill['version'] ?? ''];
            }
        }
        return $resources;
    }

    public function catalogue(?WorkspaceEntity $workspace = null, ?UserEntity $user = null): array
    {
        return array_values(array_map(static function ($r) {
            $settings = array_intersect_key($r['value'], array_flip(['type', 'model', 'access', 'mount_path', 'url', 'instructions', 'tools']));
            if ($r['kind'] === 'collaborator') {
                $settings['skills'] = array_map(static fn ($skill) => 'skill:' . MissionStore::fingerprint([$r['provider'], $skill]), $r['value']['skills'] ?? []);
            }
            return array_diff_key($r, ['value' => true]) + ['settings' => $settings, 'available' => true];
        }, $this->resources($workspace, $user)));
    }

    /**
     * The platform's base, for one model: the terminal and the place it runs in are part of each model's own qualified
     * profile, so a base set with one model's gives another its own instead of leaving it out.
     *
     * @param array{environment:string,resources?:list<string>} $base
     * @return array{environment:string,resources:list<string>}
     */
    public function suited(string $model, array $base): array
    {
        $all = $this->resources();
        $isIts = static fn (array $one): bool => $one['models'] === [] || in_array($model, $one['models'], true);
        $own = static fn (string $kind): array => array_column(array_filter($all, static fn (array $one): bool =>
            $one['kind'] === $kind && in_array($model, $one['models'], true)), 'id');
        $given = [];
        foreach ($base['resources'] ?? [] as $id) {
            $isOther = ($all[$id]['kind'] ?? '') === 'native_tool' && !$isIts($all[$id]);
            $given = [...$given, ...($isOther ? $own('native_tool') : [$id])];
        }
        $place = $base['environment'];

        return [
            'environment' => isset($all[$place]) && !$isIts($all[$place]) ? $own('environment')[0] ?? $place : $place,
            'resources' => array_values(array_unique($given)),
        ];
    }

    /**
     * Builds the immutable profile used by an administration-created agent.
     * These definitions are platform-wide, so workspace-scoped memories and
     * resources are deliberately excluded here; they are resolved at launch.
     */
    public function compileAdministrative(string $model, array $references, ?string $environment): array
    {
        $base = $this->runtime->model($model);
        $provider = Provider::profile($base);
        $all = $this->resources();
        $references = array_values(array_unique([...$references, ...($environment ? [$environment] : [])]));
        if (count($references) > 250 || array_filter($references, static fn ($id) => !is_string($id))) { throw new MissionException('invalid_agent_resources', 422); }
        $environments = array_values(array_filter($references, fn ($id) => ($all[$id]['kind'] ?? null) === 'environment'));
        if (count($environments) !== 1) { throw new MissionException('agent_environment_required', 422); }

        $profile = $base;
        foreach (self::PATHS as $kind => $path) {
            if ($kind === 'skill' && $provider !== Provider::ANTHROPIC) { $path = ['environment', 'skills']; }
            $cursor =& $profile;
            foreach (array_slice($path, 0, -1) as $part) { if (!isset($cursor[$part])) { unset($cursor); continue 2; } $cursor =& $cursor[$part]; }
            if (array_key_exists(end($path), $cursor)) { $cursor[end($path)] = []; }
            unset($cursor);
        }
        // The environment first, once: applied again later, it would wipe OpenAI skills added meanwhile.
        foreach ([...$environments, ...array_diff($references, $environments)] as $id) {
            $resource = $all[$id] ?? null;
            if (!$resource || $resource['provider'] !== $provider || ($resource['models'] !== [] && !in_array($model, $resource['models'], true))) {
                throw new MissionException('agent_resource_unavailable:' . $id, 422);
            }
            if ($resource['kind'] === 'memory') { throw new MissionException('agent_resource_workspace_required', 422); }
            // OpenAI's sub-agents are copies of the Agent (multi_agent), never configured collaborators.
            if ($resource['kind'] === 'collaborator' && $provider !== Provider::ANTHROPIC) { throw new MissionException('collaborators_need_claude', 422); }
            if ($resource['kind'] === 'environment') {
                $profile['environment'] = $resource['value'];
                if (isset($profile['environment']['plugins'])) { $profile['environment']['plugins'] = []; }
                if ($provider !== Provider::ANTHROPIC && isset($profile['environment']['skills'])) { $profile['environment']['skills'] = []; }
                continue;
            }
            $path = self::PATHS[$resource['kind']] ?? null;
            if ($path === null) { throw new MissionException('agent_resource_unavailable:' . $id, 422); }
            if ($resource['kind'] === 'skill' && $provider !== Provider::ANTHROPIC) { $path = ['environment', 'skills']; }
            $cursor =& $profile;
            foreach ($path as $part) { $cursor[$part] ??= []; $cursor =& $cursor[$part]; }
            $cursor[] = $resource['value'];
            unset($cursor);
        }
        // Claude reads a skill with its toolset's `read` tool; without it the session is refused (seen 27/09).
        if ($provider === Provider::ANTHROPIC && !empty($profile['anthropic']['skills']) && !self::reads($profile)) {
            throw new MissionException('skills_need_engine_tools', 422);
        }
        $fingerprint = RuntimeProfile::combination($model, $profile);
        $baseFingerprint = RuntimeProfile::combination($model, $base);
        if ($fingerprint === $baseFingerprint) { return $profile; }
        // Retirer un outil du moteur ne fait que restreindre le profil
        // qualifié : sa preuve le couvre. Ajouter quoi que ce soit qui n'y
        // figure pas demande une nouvelle qualification.
        if ($this->reduces($base, $profile, $provider)) {
            if (isset($base['qualification'])) { $profile['qualification'] = $base['qualification'] + ['reduced_from' => $baseFingerprint]; }
            return $profile;
        }
        if (!$this->reduces($base, $profile, $provider, self::ADDABLE)) {
            throw new MissionException('agent_composition_test_required', 422);
        }
        $profile['qualification'] = ($base['qualification'] ?? []) + ['composed_from' => $baseFingerprint];
        return $profile;
    }

    private static function reads(array $profile): bool
    {
        foreach ($profile['native_tools'] ?? [] as $toolset) {
            if (($toolset['type'] ?? '') !== 'agent_toolset_20260401') { continue; }
            $read = array_values(array_filter($toolset['configs'] ?? [], fn ($config) => ($config['name'] ?? '') === 'read'))[0] ?? [];
            if (($read['enabled'] ?? $toolset['default_config']['enabled'] ?? true) === true && ($read['permission_policy']['type'] ?? '') !== 'always_deny') { return true; }
        }
        return false;
    }

    /** Le profil composé est-il le profil qualifié, avec seulement des éléments en moins ? */
    private function reduces(array $base, array $profile, string $provider, array $addable = []): bool
    {
        $strip = function (array $value) use ($provider): array {
            foreach (self::PATHS as $kind => $path) {
                if ($kind === 'skill' && $provider !== Provider::ANTHROPIC) { $path = ['environment', 'skills']; }
                $cursor =& $value;
                foreach (array_slice($path, 0, -1) as $part) { if (!is_array($cursor[$part] ?? null)) { unset($cursor); continue 2; } $cursor =& $cursor[$part]; }
                unset($cursor[end($path)], $cursor);
            }
            unset($value['qualification']);
            return $value;
        };
        if ($strip($base) != $strip($profile)) { return false; }
        foreach (self::PATHS as $kind => $path) {
            if ($kind === 'skill' && $provider !== Provider::ANTHROPIC) { $path = ['environment', 'skills']; }
            if (in_array($kind, $addable, true)) { continue; }
            $kept = $profile; $offered = $base;
            foreach ($path as $part) { $kept = $kept[$part] ?? []; $offered = $offered[$part] ?? []; }
            foreach ($kept as $item) { if (!in_array($item, $offered, true)) { return false; } }
        }
        return true;
    }
}
