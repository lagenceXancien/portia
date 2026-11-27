<?php
declare(strict_types=1);
namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;

/** Immutable platform catalogue used by ready-to-use runtime profiles. */
final class RuntimeComponents
{
    public const KINDS = ['environment', 'skill', 'plugin', 'dependency'];
    public function __construct(private MissionStore $store) {}

    public function change(UserEntity $user, array $input, string $key): array
    {
        $this->administrator($user);
        $action = (string) ($input['action'] ?? 'draft');
        if ($action === 'draft') { return $this->draft($user, $input, $key); }
        return $this->store->transaction(function () use ($user, $input, $key, $action) {
            $row = $this->store->get((string) ($input['component_id'] ?? ''), 'platform');
            if ($row['kind'] !== 'runtime_component') { throw new MissionException('runtime_component_not_found', 404); }
            $fingerprint = MissionStore::fingerprint($input);
            $command = $this->store->create('component_change', 'platform', (string) $user->getId(), $user->getId() . ':' . $key,
                ['fingerprint' => $fingerprint], $row['id']);
            if (($command['payload']['fingerprint'] ?? '') !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($command['status'] === 'done') { return $this->store->get($command['payload']['result_id'], 'platform'); }
            if (($input['revision'] ?? null) !== $row['revision']) { throw new MissionException('runtime_component_changed', 409); }
            if ($action === 'publish') {
                if ($row['status'] !== 'draft' || ($input['reviewed'] ?? false) !== true || trim((string) ($input['evidence'] ?? '')) === '') {
                    throw new MissionException('runtime_component_review_required', 422);
                }
                $row['payload']['evidence'] = mb_substr(trim((string) $input['evidence']), 0, 1000);
                $row['payload']['published_at'] = time(); $row['status'] = 'published';
            } elseif ($action === 'withdraw') {
                if ($row['status'] !== 'published') { throw new MissionException('runtime_component_not_published', 409); }
                $row['status'] = 'withdrawn'; $row['payload']['withdrawn_at'] = time();
            } else { throw new MissionException('unsupported_runtime_component_action', 422); }
            $row = $this->store->save($row);
            $command['status'] = 'done'; $command['payload']['result_id'] = $row['id']; $this->store->save($command);
            return $row;
        });
    }

    private function draft(UserEntity $user, array $input, string $key): array
    {
        $kind = (string) ($input['kind'] ?? ''); $name = trim((string) ($input['name'] ?? ''));
        $version = trim((string) ($input['version'] ?? '')); $definition = $input['definition'] ?? null;
        if (!in_array($kind, self::KINDS, true) || $name === '' || mb_strlen($name) > 100 || $version === '' || mb_strlen($version) > 100
            || !is_array($definition) || strlen(MissionStore::json($definition)) > 150000) { throw new MissionException('invalid_runtime_component', 422); }
        $this->rejectSecrets($definition);
        if ($kind === 'environment' && !in_array($definition['type'] ?? '', ['none', 'openai_hosted', 'private_extension', 'anthropic_hosted', 'anthropic_self_hosted'], true)) {
            throw new MissionException('invalid_runtime_environment', 422);
        }
        if ($kind !== 'environment' && (empty($definition['integrity']) || !is_string($definition['integrity']))) {
            throw new MissionException('runtime_component_integrity_required', 422);
        }
        $this->validateDefinition($kind, $definition);
        $payload = ['kind' => $kind, 'name' => $name, 'version' => $version, 'definition' => $definition,
            'previous_version_id' => $input['previous_version_id'] ?? null,
            'fingerprint' => MissionStore::fingerprint([$kind, $name, $version, $definition])];
        $row = $this->store->create('runtime_component', 'platform', (string) $user->getId(), $user->getId() . ':' . $key, $payload, status: 'draft');
        if (($row['payload']['fingerprint'] ?? '') !== $payload['fingerprint']) { throw new MissionException('idempotency_payload_mismatch'); }
        return $row;
    }

    public function visible(UserEntity $user): array
    {
        $this->administrator($user, AdminPermission::AGENTS_VIEW);
        return array_values(iterator_to_array($this->store->all('runtime_component', 'platform'), false));
    }

    public function resolve(array $references): array
    {
        if (count($references) > 100) { throw new MissionException('too_many_runtime_components', 422); }
        $resolved = [];
        foreach ($references as $reference) {
            if (!is_array($reference) || !in_array($reference['kind'] ?? '', self::KINDS, true)) { throw new MissionException('invalid_runtime_component_reference', 422); }
            $row = $this->store->get((string) ($reference['id'] ?? ''), 'platform');
            if ($row['kind'] !== 'runtime_component' || $row['status'] !== 'published' || $row['payload']['kind'] !== $reference['kind']
                || (!empty($reference['fingerprint']) && $reference['fingerprint'] !== $row['payload']['fingerprint'])) {
                throw new MissionException('runtime_component_not_published', 422);
            }
            $resolved[] = ['id' => $row['id'], 'kind' => $row['payload']['kind'], 'name' => $row['payload']['name'],
                'version' => $row['payload']['version'], 'fingerprint' => $row['payload']['fingerprint'], 'definition' => $row['payload']['definition']];
        }
        return $resolved;
    }

    /** Materialize exact, published component versions into the provider profile. */
    public function apply(array $profile, array $components): array
    {
        // The environment must be materialized before its attachments, whatever
        // order the checkboxes were selected in the administration form.
        usort($components, fn ($a, $b) => ($a['kind'] === 'environment' ? 0 : 1) <=> ($b['kind'] === 'environment' ? 0 : 1));
        $environment = $profile['environment'] ?? ['type' => 'none'];
        $environmentCount = 0;
        foreach ($components as $component) {
            $definition = $component['definition'];
            switch ($component['kind']) {
                case 'environment':
                    if (++$environmentCount > 1) { throw new MissionException('multiple_runtime_environments', 422); }
                    $environment = $definition;
                    break;
                case 'skill':
                case 'plugin':
                    if (\AgentWork\Domain\Provider::profile($profile) === \AgentWork\Domain\Provider::ANTHROPIC) {
                        $converted = \AgentWork\Infrastructure\Anthropic\PluginImport::inspect($definition);
                        if (!$converted['complete']) { throw new MissionException('plugin_adaptation_required:' . implode(',', $converted['unsupported']), 422); }
                        $profile['anthropic']['skills'] = [...($profile['anthropic']['skills'] ?? []), ...$converted['skills']];
                        break;
                    }
                    $field = $component['kind'] . 's';
                    // Forme `skill_reference` relevée dans la documentation du 15/09.
                    $environment[$field] = [...($environment[$field] ?? []), isset($definition['reference'])
                        ? ['type' => 'skill_reference', 'skill_id' => $definition['reference']['skill_id'], 'version' => $definition['reference']['version'] ?? 'latest']
                        : $definition['attachment']];
                    break;
                case 'dependency':
                    if (\AgentWork\Domain\Provider::profile($profile) === \AgentWork\Domain\Provider::ANTHROPIC) {
                        if ((!empty($definition['packages']) && (!empty($environment['environment_id']) || ($environment['type'] ?? '') === 'anthropic_self_hosted')) || !empty($definition['setup_commands'])) { throw new MissionException('dependency_setup_requires_environment_image', 422); }
                        foreach ($definition['packages'] ?? [] as $manager => $packages) {
                            $target = ['python' => 'pip', 'system' => 'apt', 'npm' => 'npm'][$manager];
                            $environment['config']['packages'][$target] = array_values(array_unique([...($environment['config']['packages'][$target] ?? []), ...$packages]));
                        }
                        break;
                    }
                    foreach (($definition['packages'] ?? []) as $manager => $packages) {
                        $environment['packages'][$manager] = array_values(array_unique([
                            ...($environment['packages'][$manager] ?? []), ...$packages,
                        ]));
                    }
                    $environment['setup_commands'] = [
                        ...($environment['setup_commands'] ?? []), ...($definition['setup_commands'] ?? []),
                    ];
                    break;
            }
        }
        if (($environment['type'] ?? 'none') === 'none' && $components !== []) {
            throw new MissionException('runtime_environment_required_for_components', 422);
        }
        $profile['environment'] = $environment;
        return $profile;
    }

    private function validateDefinition(string $kind, array $definition): void
    {
        if ($kind === 'environment') {
            if (($definition['type'] ?? '') === 'openai_hosted') {
                $allowed = ['type', 'network', 'environment_template_id', 'env', 'files', 'packages', 'setup_commands', 'skills', 'plugins', 'capability_directories'];
                if (array_diff(array_keys($definition), $allowed)) { throw new MissionException('unsupported_runtime_environment_field', 422); }
                self::validateNetwork($definition['network'] ?? null);
                self::validateEnv($definition['env'] ?? null);
                $template = $definition['environment_template_id'] ?? null;
                if ($template !== null && (!is_string($template) || trim($template) === '' || mb_strlen($template) > 200)) { throw new MissionException('invalid_runtime_environment', 422); }
            }
            return;
        }
        if (in_array($kind, ['skill', 'plugin'], true) && ($definition['provider'] ?? '') === \AgentWork\Domain\Provider::ANTHROPIC) {
            $converted = \AgentWork\Infrastructure\Anthropic\PluginImport::inspect($definition);
            if (!$converted['complete']) { throw new MissionException('plugin_adaptation_required:' . implode(',', $converted['unsupported']), 422); }
            return;
        }
        // Un skill enregistré chez le fournisseur (`/v1/skills`) se référence
        // par son identifiant et sa version ; rien n'est embarqué.
        if ($kind === 'skill' && isset($definition['reference'])) {
            $reference = $definition['reference'];
            $version = is_array($reference) ? ($reference['version'] ?? 'latest') : null;
            if (!is_array($reference) || !is_string($reference['skill_id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $reference['skill_id'])
                || !($version === 'latest' || (is_int($version) && $version >= 1) || (is_string($version) && preg_match('/^[1-9][0-9]*$/D', $version)))) {
                throw new MissionException('invalid_runtime_skill_reference', 422);
            }
            return;
        }
        if (in_array($kind, ['skill', 'plugin'], true)) {
            $attachment = $definition['attachment'] ?? null;
            if (!is_array($attachment) || ($attachment['type'] ?? '') !== 'inline' || trim((string) ($attachment['name'] ?? '')) === ''
                || trim((string) ($attachment['description'] ?? '')) === '' || ($attachment['source']['type'] ?? '') !== 'base64'
                || ($attachment['source']['media_type'] ?? '') !== 'application/zip' || !is_string($attachment['source']['data'] ?? null)
                || base64_decode($attachment['source']['data'], true) === false) {
                throw new MissionException('invalid_runtime_' . $kind . '_attachment', 422);
            }
            return;
        }
        $packages = $definition['packages'] ?? [];
        if (!is_array($packages) || array_diff(array_keys($packages), ['python', 'system', 'npm'])) { throw new MissionException('invalid_runtime_dependency', 422); }
        foreach ($packages as $values) {
            if (!is_array($values) || array_filter($values, fn ($value) => !is_string($value) || trim($value) === '')) { throw new MissionException('invalid_runtime_dependency', 422); }
        }
        foreach (($definition['setup_commands'] ?? []) as $command) {
            if (!is_array($command) || trim((string) ($command['command'] ?? '')) === '') { throw new MissionException('invalid_runtime_dependency', 422); }
        }
    }

    /**
     * Ce que le conteneur peut atteindre.
     *
     * Le fournisseur n'accepte que des noms d'hôtes exacts : ni joker, ni
     * protocole, ni chemin, ni port, et un sous-domaine compte pour lui-même.
     * Une liste refusée là-bas ferait échouer la demande à sa création, donc
     * elle est refusée ici, à la publication.
     */
    private static function validateNetwork(mixed $network): void
    {
        if ($network === null) { return; }
        $access = is_array($network) ? ($network['access'] ?? null) : null;
        if (!in_array($access, ['enabled', 'disabled', 'restricted'], true)) { throw new MissionException('invalid_runtime_network', 422); }
        $domains = $network['allowed_domains'] ?? [];
        if ($access !== 'restricted') {
            if ($domains !== []) { throw new MissionException('invalid_runtime_network', 422); }
            return;
        }
        if (!is_array($domains) || count($domains) < 1 || count($domains) > 100) { throw new MissionException('invalid_runtime_network', 422); }
        foreach ($domains as $domain) {
            if (!is_string($domain) || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $domain)) {
                throw new MissionException('invalid_runtime_network', 422);
            }
        }
    }

    /**
     * Des variables de chaîne, sans les noms que le fournisseur réserve
     * (`PATH`, `CODEX_*`, `OPENAI_API_KEY`). Les secrets, eux, sont refusés
     * par leur nom plus haut, comme partout dans une définition.
     */
    private static function validateEnv(mixed $env): void
    {
        if ($env === null) { return; }
        if (!is_array($env) || count($env) > 100) { throw new MissionException('invalid_runtime_env', 422); }
        foreach ($env as $name => $value) {
            if (!is_string($name) || !preg_match('/^[A-Z_][A-Z0-9_]*$/D', $name) || !is_string($value) || strlen($value) > 4096
                || in_array($name, ['PATH', 'OPENAI_API_KEY'], true) || str_starts_with($name, 'CODEX_')) {
                throw new MissionException('invalid_runtime_env', 422);
            }
        }
    }

    private function rejectSecrets(array $value): void
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/(?:secret|password|token|api[_-]?key|credential)/i', $key)) { throw new MissionException('runtime_component_secret_forbidden', 422); }
            if (is_array($item)) { $this->rejectSecrets($item); }
        }
    }
    /** Reading needs admin.agents.view, changing needs admin.agents.manage (admin roles, lot 4). */
    private function administrator(UserEntity $user, AdminPermission $right = AdminPermission::AGENTS_MANAGE): void
    {
        if (!$user->canAdmin($right)) { throw new MissionException('platform_administrator_required', 403); }
    }
}
