<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
/** Local ownership is authoritative: an Anthropic identifier alone never grants access. */
final class AgentMemories
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private ManagedAgentsClient $client) {}
    public function availability(): array { return ['configured' => $this->client->configured(), 'reason' => $this->client->configured() ? null : 'anthropic_api_key_missing']; }
    public function visible(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user); $result = [];
        foreach ($this->store->all('agent_memory', (string) $workspace->getId()) as $row) {
            if ($row['status'] === 'deleted') { continue; }
            try { $this->authorize($row, $workspace, $user); $result[] = $this->view($row, $user); } catch (MissionException) {}
        }
        return $result;
    }
    public function create(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user);
        $scope = $input['scope'] ?? 'user'; $target = $input['target_id'] ?? null;
        if (!in_array($scope, ['user', 'assistant', 'work_folder'], true) || !is_string($input['name'] ?? null) || trim($input['name']) === '' || strlen($input['name']) > 120) { throw new MissionException('invalid_memory_scope', 422); }
        if ($scope !== 'user') { $this->access->sources([['type' => $scope, 'id' => $target]], $workspace, $user); }
        $days = $input['retention_days'] ?? null;
        if (!is_int($days) || $days < 1 || $days > 3650) { throw new MissionException('memory_retention_required', 422); }
        $payload = ['name' => trim($input['name']), 'scope' => $scope, 'target_id' => $target, 'retention_days' => $days,
            'expires_at' => time() + $days * 86400, 'fingerprint' => MissionStore::fingerprint($input)];
        $row = $this->store->create('agent_memory', (string) $workspace->getId(), (string) $user->getId(), $user->getId() . ':' . $key, $payload);
        if ($row['payload']['fingerprint'] !== $payload['fingerprint']) { throw new MissionException('idempotency_payload_mismatch'); }
        if (empty($row['payload']['remote_id'])) {
            $name = 'avatawork-' . $row['id'];
            if (!empty($row['payload']['creation_started'])) {
                $matches = array_values(array_filter(iterator_to_array($this->client->pages('/memory_stores'), false), fn ($r) => ($r['name'] ?? '') === $name));
                if (count($matches) !== 1) { throw new MissionException('memory_creation_requires_reconciliation'); }
                $remote = $matches[0];
            } else {
                $row['payload']['creation_started'] = true; $row = $this->store->save($row);
                try { $remote = $this->client->request('POST', '/memory_stores', ['name' => $name, 'description' => $payload['name']]); }
                catch (\Throwable $e) {
                    if (ManagedAgentsClient::rejected($e)) { $row['payload']['creation_started'] = false; $this->store->save($row); }
                    throw $e;
                }
            }
            $row['payload']['remote_id'] = ManagedAgentsClient::id($remote['id']); $row['status'] = 'active'; $row = $this->store->save($row);
        }
        $this->scheduleExpiry($row);
        return $this->view($row, $user);
    }
    public function read(string $id, WorkspaceEntity $workspace, UserEntity $user, string $action, array $input = []): array
    {
        $row = $this->store->get($id, (string) $workspace->getId()); $this->authorize($row, $workspace, $user);
        $base = '/memory_stores/' . ManagedAgentsClient::id($row['payload']['remote_id']);
        return match ($action) {
            'contents', 'export' => ['data' => iterator_to_array($this->client->pages($base . '/memories', ['view' => 'full']), false)],
            'versions' => ['data' => iterator_to_array($this->client->pages($base . '/memory_versions', isset($input['memory_id']) ? ['memory_id' => ManagedAgentsClient::id($input['memory_id'])] : []), false)],
            'version' => $this->client->request('GET', $base . '/memory_versions/' . ManagedAgentsClient::id($input['version_id'])),
            default => throw new MissionException('invalid_memory_action', 422),
        };
    }
    public function change(string $id, WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $row = $this->store->get($id, (string) $workspace->getId()); $this->authorize($row, $workspace, $user, true, ($input['action'] ?? '') === 'delete_store');
        $command = $this->store->create('memory_command', $row['workspace_id'], $row['owner_id'], $row['id'] . ':' . $key,
            ['fingerprint' => MissionStore::fingerprint($input)], $row['id']);
        if ($command['payload']['fingerprint'] !== MissionStore::fingerprint($input)) { throw new MissionException('idempotency_payload_mismatch'); }
        if ($command['status'] === 'done') { return ['status' => 'done']; }
        $base = '/memory_stores/' . ManagedAgentsClient::id($row['payload']['remote_id']);
        $action = $input['action'] ?? '';
        if ($action === 'accept' && $row['status'] === 'review') {
            $row['status'] = 'active'; $this->store->save($row);
        } elseif ($action === 'delete_store') {
            $this->remove($base); $row['status'] = 'deleted'; $row['payload'] = array_intersect_key($row['payload'], array_flip(['remote_id', 'scope', 'target_id', 'name'])); $this->store->save($row);
        } elseif ($action === 'redact') {
            $this->client->request('POST', $base . '/memory_versions/' . ManagedAgentsClient::id($input['version_id']) . '/redact');
        } elseif ($action === 'delete') {
            $this->remove($base . '/memories/' . ManagedAgentsClient::id($input['memory_id']));
        } elseif (in_array($action, ['create', 'edit', 'restore'], true)) {
            if ($action === 'restore') {
                $version = $this->client->request('GET', $base . '/memory_versions/' . ManagedAgentsClient::id($input['version_id']));
                if (($version['memory_id'] ?? '') !== ($input['memory_id'] ?? '') || !is_string($version['content'] ?? null)) { throw new MissionException('memory_version_unavailable', 422); }
                $input['content'] = $version['content'];
            }
            $content = $input['content'] ?? null;
            if (!is_string($content) || strlen($content) > 102400) { throw new MissionException('invalid_memory_content', 422); }
            if ($action === 'create') {
                $path = $input['path'] ?? '';
                if (!is_string($path) || !preg_match('#^/(?!.*(?:/\.{1,2}(?:/|$)|//))[^\x00-\x1f]+$#uD', $path) || strlen($path) > 1024) { throw new MissionException('invalid_memory_path', 422); }
                $matches = array_values(array_filter(iterator_to_array($this->client->pages($base . '/memories'), false), fn ($m) => $m['path'] === $path));
                if ($matches !== []) {
                    if (empty($command['payload']['started']) || count($matches) !== 1 || ($matches[0]['content_sha256'] ?? '') !== hash('sha256', $content)) { throw new MissionException('memory_path_exists', 409); }
                } else {
                    if (!empty($command['payload']['started'])) { throw new MissionException('memory_creation_requires_reconciliation'); }
                    $command['payload']['started'] = true; $command = $this->store->save($command);
                    try { $this->client->request('POST', $base . '/memories', ['path' => $path, 'content' => $content]); }
                    catch (\Throwable $e) {
                        if (ManagedAgentsClient::rejected($e)) { $command['payload']['started'] = false; $this->store->save($command); }
                        throw $e;
                    }
                }
            } else {
                if (!preg_match('/^[a-f0-9]{64}$/D', $input['content_sha256'] ?? '')) { throw new MissionException('memory_precondition_required', 422); }
                $this->client->request('POST', $base . '/memories/' . ManagedAgentsClient::id($input['memory_id']),
                    ['content' => $content, 'precondition' => ['type' => 'content_sha256', 'content_sha256' => $input['content_sha256']]]);
            }
        } else { throw new MissionException('invalid_memory_action', 422); }
        $command['status'] = 'done'; $this->store->save($command); return ['status' => 'done'];
    }
    public function validateReferences(WorkspaceEntity $workspace, UserEntity $user, array $references, bool $learning): void
    {
        foreach ($references as $ref) {
            $write = ($ref['access'] ?? 'read_only') === 'read_write';
            if ($write && !$learning) { throw new MissionException('persistent_learning_not_enabled', 403); }
            $row = $this->store->get($ref['id'], (string) $workspace->getId());
            $this->authorize($row, $workspace, $user, $write);
            if ($row['status'] !== 'active' || ($row['payload']['expires_at'] ?? 0) <= time()) { throw new MissionException('memory_review_or_renewal_required', 403); }
        }
    }
    public function mounts(array $mission): array
    {
        [$workspace, $user] = $this->access->identities($mission); $resources = [];
        $options = $mission['payload']['configuration']['profile']['anthropic'] ?? [];
        foreach ($options['memory_refs'] ?? [] as $ref) {
            $row = $this->store->get($ref['id'], $mission['workspace_id']);
            $write = ($ref['access'] ?? 'read_only') === 'read_write';
            if ($write && ($options['persistent_learning'] ?? false) !== true) { throw new MissionException('persistent_learning_not_enabled', 403); }
            $this->authorize($row, $workspace, $user, $write);
            if ($row['status'] !== 'active' || ($row['payload']['expires_at'] ?? 0) <= time()) { throw new MissionException('memory_review_or_renewal_required', 403); }
            foreach ($mission['payload']['collaborators'] ?? [] as $collaborator) {
                if ($collaborator !== $mission['owner_id']) {
                    [, $participant] = $this->access->identities(array_replace($mission, ['owner_id' => $collaborator]));
                    $this->authorize($row, $workspace, $participant, $write);
                }
            }
            $resources[] = ['type' => 'memory_store', 'memory_store_id' => $row['payload']['remote_id'], 'access' => $write ? 'read_write' : 'read_only'];
        }
        return $resources;
    }
    public function dreamInput(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $memory = $this->store->get((string) ($input['memory_id'] ?? ''), (string) $workspace->getId());
        $this->authorize($memory, $workspace, $user, true);
        $ids = $input['mission_ids'] ?? [];
        if (!is_array($ids) || count($ids) < 1 || count($ids) > 100) { throw new MissionException('dream_session_selection_required', 422); }
        $sessions = [];
        foreach ($ids as $id) {
            $mission = $this->store->get($id, (string) $workspace->getId()); $this->access->assert($mission, $workspace, $user);
            if (\AgentWork\Domain\Provider::mission($mission) !== \AgentWork\Domain\Provider::ANTHROPIC || empty($mission['payload']['session_id']) || !in_array($mission['status'], ['succeeded', 'failed', 'cancelled'], true)) { throw new MissionException('dream_requires_finished_claude_sessions', 422); }
            $sessions[] = $mission['payload']['session_id'];
        }
        return ['memory_id' => $memory['id'], 'mission_ids' => array_values(array_unique($ids)), 'inputs' => [['type' => 'memory_store', 'memory_store_id' => $memory['payload']['remote_id']], ['type' => 'sessions', 'session_ids' => array_values(array_unique($sessions))]]];
    }
    public function assertDreamAccess(array $mission): void
    {
        [$workspace, $user] = $this->access->identities($mission);
        $dream = $mission['payload']['configuration']['dream'];
        $current = $this->dreamInput($workspace, $user, $dream);
        if ($current['inputs'] !== $dream['inputs']) { throw new MissionException('dream_context_changed', 403); }
    }
    public function adoptDream(array $mission, string $remoteId): void
    {
        $source = $this->store->get($mission['payload']['configuration']['dream']['memory_id'], $mission['workspace_id']);
        $payload = array_intersect_key($source['payload'], array_flip(['scope', 'target_id', 'retention_days']));
        $payload += ['name' => 'Consolidation · ' . $source['payload']['name'], 'remote_id' => ManagedAgentsClient::id($remoteId),
            'expires_at' => time() + ($source['payload']['retention_days'] ?? 30) * 86400, 'origin_memory_id' => $source['id'], 'dream_mission_id' => $mission['id']];
        $row = $this->store->create('agent_memory', $mission['workspace_id'], $mission['owner_id'], 'dream-output:' . $remoteId, $payload, status: 'review');
        $this->scheduleExpiry($row);
    }
    private function scheduleExpiry(array $row): void
    {
        $job = $this->store->create('memory_cleanup', $row['workspace_id'], $row['owner_id'], $row['id'], [], $row['id']);
        $job['next_at'] = $row['payload']['expires_at']; $this->store->save($job);
    }
    public function eraseOwned(string $owner): void
    {
        foreach ($this->store->owned($owner) as $row) {
            if ($row['kind'] !== 'agent_memory') { continue; }
            if (!empty($row['payload']['remote_id'])) { $this->remove('/memory_stores/' . ManagedAgentsClient::id($row['payload']['remote_id'])); }
            elseif (!empty($row['payload']['creation_started'])) { throw new MissionException('memory_creation_requires_reconciliation'); }
            foreach (['memory_command', 'memory_cleanup'] as $kind) { foreach ($this->store->all($kind, $row['workspace_id'], $row['id']) as $child) { $this->store->delete($child['id']); } }
            $this->store->delete($row['id']);
        }
    }
    public function expire(): void
    {
        foreach ($this->store->due('memory_cleanup', 100) as $job) {
            try {
                $row = $this->store->get($job['parent_id']);
                if (!empty($row['payload']['remote_id'])) { $this->remove('/memory_stores/' . ManagedAgentsClient::id($row['payload']['remote_id'])); }
                $row['status'] = 'deleted'; $this->store->save($row); $job['status'] = 'done'; $this->store->save($job);
            } catch (\Throwable) { $job['next_at'] = time() + 300; $this->store->save($job); }
        }
    }
    private function authorize(array $row, WorkspaceEntity $workspace, UserEntity $user, bool $write = false, bool $allowDeleted = false): void
    {
        $this->access->member($workspace, $user);
        if ($row['kind'] !== 'agent_memory' || $row['workspace_id'] !== (string) $workspace->getId() || !in_array($row['status'], $allowDeleted ? ['active', 'review', 'deleted'] : ['active', 'review'], true)) { throw new MissionException('memory_not_available', 404); }
        if ($write && $row['owner_id'] !== (string) $user->getId()) { throw new MissionException('memory_read_only', 403); }
        if (($row['payload']['scope'] ?? '') === 'user') {
            if ($row['owner_id'] !== (string) $user->getId()) { throw new MissionException('memory_not_available', 404); }
        } else { $this->access->sources([['type' => $row['payload']['scope'], 'id' => $row['payload']['target_id']]], $workspace, $user); }
    }
    private function view(array $row, UserEntity $user): array { return ['id' => $row['id'], 'name' => $row['payload']['name'], 'scope' => $row['payload']['scope'], 'target_id' => $row['payload']['target_id'] ?? null, 'expires_at' => $row['payload']['expires_at'], 'can_edit' => $row['owner_id'] === (string) $user->getId(), 'status' => $row['status']]; }
    private function remove(string $path): void { try { $this->client->request('DELETE', $path); } catch (MissionException $e) { if ($e->reason !== 'anthropic_http_404') { throw $e; } } }
}
