<?php
declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;

/** Administrative resources are reusable by agents; credentials remain in integrations. */
final class AgentManagedResources
{
    /** An uploaded skill is one resource published at several engines (AgentSkills). */
    public const ALL = 'all';

    public function __construct(private MissionStore $store) {}

    /** @return list<array<string,mixed>> */
    public function all(UserEntity $user): array
    {
        $this->administrator($user, AdminPermission::AGENTS_VIEW);

        return array_map($this->present(...), iterator_to_array($this->store->all('agent_resource', 'platform'), false));
    }

    /** @return array<string,mixed> */
    public function read(UserEntity $user, string $id): array
    {
        $this->administrator($user, AdminPermission::AGENTS_VIEW);
        $row = $this->store->get($id, 'platform');
        if ($row['kind'] !== 'agent_resource') { throw new MissionException('resource_not_found', 404); }

        return $this->present($row);
    }

    /** @return array<string,mixed> */
    public function publish(UserEntity $user, array $input, string $key): array
    {
        return $this->save($user, $input, $key);
    }

    /** @return array<string,mixed> */
    public function save(UserEntity $user, array $input, string $key, ?string $id = null): array
    {
        $this->administrator($user);
        $payload = $this->payload($input);
        $status = filter_var($input['status'] ?? true, FILTER_VALIDATE_BOOL) ? 'published' : 'inactive';

        if ($id === null) {
            $row = $this->store->create('agent_resource', 'platform', (string) $user->getId(), $user->getId() . ':' . $key, $payload, status: $status);
            if ($row['payload']['version'] !== $payload['version']) { throw new MissionException('idempotency_payload_mismatch', 409); }
        } else {
            $previous = $this->store->get($id, 'platform');
            if ($previous['kind'] !== 'agent_resource') { throw new MissionException('resource_not_found', 404); }
            if (!isset($input['revision']) || (int) $input['revision'] !== $previous['revision']) { throw new MissionException('agent_resource_changed', 409); }
            // Definitions are immutable once another agent can reference them.
            // A change creates a successor and withdraws the old version; an
            // existing composition therefore never starts using new behaviour
            // silently.
            $payload['previous_version_id'] = $previous['id'];
            $payload['version'] = substr(MissionStore::fingerprint($payload), 0, 12);
            $row = $this->store->transaction(function () use ($previous, $payload, $status, $user, $key) {
                // A skill's earlier version stays usable: each Agent moves to the new one when its administrator chooses (27/09).
                if (($previous['payload']['kind'] ?? '') !== 'skill') {
                    $previous['status'] = 'inactive';
                    $this->store->save($previous);
                }
                return $this->store->create('agent_resource', 'platform', (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: $status);
            });
        }

        return $this->present($row);
    }

    /** Deleted for good, unless an Agent still composes with it (26/09). */
    public function delete(UserEntity $user, string $id): void
    {
        $this->administrator($user);
        $row = $this->store->get($id, 'platform');
        if ($row['kind'] !== 'agent_resource') { throw new MissionException('resource_not_found', 404); }
        foreach ($this->store->referencing('agent_definition', 'managed:' . $id) as $agent) {
            $uses = array_filter($agent['payload']['resources'] ?? [], fn ($ref) => $ref === 'managed:' . $id || str_starts_with((string) $ref, 'managed:' . $id . '@'));
            if ($uses !== []) { throw new MissionException('agent_resource_in_use', 409); }
        }
        $this->store->delete($id);
    }

    /** Activation is not a new definition version. */
    public function setStatus(UserEntity $user, string $id, bool $active, int $revision): array
    {
        $this->administrator($user);
        $row = $this->store->get($id, 'platform');
        if ($row['kind'] !== 'agent_resource') { throw new MissionException('resource_not_found', 404); }
        if ($row['revision'] !== $revision) { throw new MissionException('agent_resource_changed', 409); }
        $row['status'] = $active ? 'published' : 'inactive';

        return $this->present($this->store->save($row));
    }

    /** @return array<string,mixed> */
    private function payload(array $input): array
    {
        if (!in_array($input['kind'] ?? '', ['native_tool', 'skill', 'collaborator', 'environment', 'plugin'], true)
            || !in_array($input['provider'] ?? '', [Provider::OPENAI, Provider::ANTHROPIC, self::ALL], true)
            || (($input['provider'] ?? '') === self::ALL) !== (($input['kind'] ?? '') === 'skill' && isset($input['definition']['targets']))
            || !is_string($input['name'] ?? null) || trim($input['name']) === '' || strlen($input['name']) > 160
            || !is_array($input['definition'] ?? null) || empty($input['definition']) || strlen(MissionStore::json($input['definition'])) > 100000) { throw new MissionException('invalid_agent_resource', 422); }

        $this->assertNoSecrets($input['definition']);
        $d = $input['definition'];
        if ($input['provider'] === self::ALL) { self::assertTargets($d['targets']); }
        if ($input['provider'] === Provider::ANTHROPIC && $input['kind'] === 'skill'
            && (!in_array($d['type'] ?? '', ['anthropic','custom'], true) || empty($d['skill_id']) || empty($d['version']) || $d['version'] === 'latest')) { throw new MissionException('pinned_skill_version_required', 422); }
        if ($input['kind'] === 'collaborator' && (!in_array($d['type'] ?? '', ['self','advisor','specialist'], true)
            || ($d['type'] !== 'self' && (!is_string($d['model'] ?? null) || trim($d['model']) === '')))) { throw new MissionException('invalid_agent_roster', 422); }
        if ($input['kind'] === 'collaborator') {
            foreach (['tools', 'skills'] as $list) {
                if (isset($d[$list]) && (!is_array($d[$list]) || !array_is_list($d[$list]))) { throw new MissionException('invalid_agent_roster', 422); }
            }
            if (isset($d['instructions']) && (!is_string($d['instructions']) || mb_strlen($d['instructions']) > 32000)) { throw new MissionException('invalid_agent_roster', 422); }
            foreach ($d['tools'] ?? [] as $tool) { if (!is_string($tool) || $tool === '') { throw new MissionException('invalid_agent_roster', 422); } }
            foreach ($d['skills'] ?? [] as $skill) {
                if (!is_array($skill) || !in_array($skill['type'] ?? '', ['anthropic', 'custom'], true)
                    || !is_string($skill['skill_id'] ?? null) || trim($skill['skill_id']) === ''
                    || !is_string($skill['version'] ?? null) || trim($skill['version']) === '' || $skill['version'] === 'latest') { throw new MissionException('pinned_skill_version_required', 422); }
            }
        }
        if (in_array($input['kind'], ['environment', 'native_tool'], true) && (!is_string($d['type'] ?? null) || trim($d['type']) === '')) { throw new MissionException('invalid_agent_resource', 422); }
        if (!is_string($input['description'] ?? '') || strlen($input['description'] ?? '') > 1000) { throw new MissionException('invalid_agent_resource', 422); }
        $spaces = $input['workspace_ids'] ?? [];
        if (!is_array($spaces) || array_filter($spaces, fn ($resourceId) => !is_string($resourceId) || !preg_match('/^[a-f0-9-]{36}$/Di', $resourceId))) { throw new MissionException('invalid_agent_resource_scope', 422); }

        $payload = array_intersect_key($input, array_flip(['kind','provider','name','definition','workspace_ids','description','previous_version_id']));
        $payload += ['workspace_ids' => [], 'description' => ''];
        $payload['version'] = substr(MissionStore::fingerprint($payload), 0, 12);

        return $payload;
    }

    /** @return array<string,mixed> */
    private function present(array $row): array
    {
        return array_merge([
            'id' => $row['id'],
            'revision' => $row['revision'],
            'created_at' => date(DATE_ATOM, $row['created_at']),
            'updated_at' => date(DATE_ATOM, $row['updated_at']),
            // Retain the original API shape for callers that compare a published version.
            'payload' => $row['payload'],
        ], $row['payload'], ['status' => $row['status'] === 'published' ? 1 : 0]);
    }

    /** One pinned reference per engine, in the shape that engine expects. */
    private static function assertTargets(mixed $targets): void
    {
        if (!is_array($targets) || $targets === [] || array_diff(array_keys($targets), [Provider::ANTHROPIC, Provider::OPENAI])) { throw new MissionException('invalid_agent_resource', 422); }
        $claude = $targets[Provider::ANTHROPIC] ?? null;
        if ($claude !== null && (($claude['type'] ?? '') !== 'custom' || !is_string($claude['skill_id'] ?? null) || $claude['skill_id'] === ''
            || !is_string($claude['version'] ?? null) || $claude['version'] === '' || $claude['version'] === 'latest')) { throw new MissionException('pinned_skill_version_required', 422); }
        $openai = $targets[Provider::OPENAI] ?? null;
        if ($openai !== null && (($openai['type'] ?? '') !== 'sandbox' || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', (string) ($openai['name'] ?? ''))
            || !preg_match('/^[a-f0-9]{64}$/D', (string) ($openai['archive'] ?? '')))) { throw new MissionException('pinned_skill_version_required', 422); }
    }

    /** Reading needs admin.agents.view, changing needs admin.agents.manage (admin roles, lot 4). */
    private function administrator(UserEntity $user, AdminPermission $right = AdminPermission::AGENTS_MANAGE): void
    {
        if (!$user->canAdmin($right)) { throw new MissionException('platform_administrator_required', 403); }
    }

    private function assertNoSecrets(array $value): void
    {
        foreach ($value as $key => $item) {
            if (preg_match('/^(?:api_key|secret|password|token|authorization|headers|credentials)$/i', (string) $key)) { throw new MissionException('resource_secrets_use_connection', 422); }
            if (is_array($item)) { $this->assertNoSecrets($item); }
            if (is_string($item) && preg_match('~https?://[^/@]+:[^/@]+@~i', $item)) { throw new MissionException('resource_secrets_use_connection', 422); }
        }
    }
}
