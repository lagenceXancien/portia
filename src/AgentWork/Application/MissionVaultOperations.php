<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\OpenAi\{AgentsClient, SessionConfiguration};
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;

/** Durable rotation/removal of mission-only gateway credentials. No secrets enter the UI. */
final class MissionVaultOperations
{
    public function __construct(private MissionStore $store, private AgentsClient $client, private SessionConfiguration $configuration, private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null) {}
    public function request(UserEntity $user, array $input, string $key): array
    {
        if (!$user->canAdmin(AdminPermission::AGENTS_MANAGE)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        if (!in_array($input['operation'] ?? '', ['rotate', 'revoke', 'delete', 'reconcile_creation', 'reconcile_credential'], true) || ($input['reviewed'] ?? false) !== true) { throw new MissionException('vault_review_required', 422); }
        return $this->store->transaction(function () use ($user, $input, $key) {
            $vault = $this->store->get((string) ($input['vault_id'] ?? ''));
            if ($vault['kind'] !== 'vault') { throw new MissionException('vault_not_found', 404); }
            $mission = $this->store->get($vault['parent_id'], $vault['workspace_id']);
            if ($mission['kind'] !== 'mission') { throw new MissionException('mission_not_found', 404); }
            if (str_starts_with((string) $input['operation'], 'reconcile_')) {
                return $this->reconcile($user, $vault, $mission, $input, $key);
            }
            $fingerprint = MissionStore::fingerprint($input);
            $job = $this->store->create('vault_operation', $vault['workspace_id'], (string) $user->getId(), $user->getId() . ':' . $key,
                ['vault_id' => $vault['id'], 'operation' => $input['operation'], 'fingerprint' => $fingerprint], $mission['id']);
            if ($job['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($job['revision'] > 1) { return ['id' => $job['id'], 'status' => $job['status']]; }
            if (!empty($mission['payload']['vault_operation_id'])) {
                $previous = $this->store->get($mission['payload']['vault_operation_id']);
                if (!in_array($previous['status'], ['done', 'superseded'], true)) { throw new MissionException('vault_operation_pending'); }
            }
            $current = ($vault['payload']['attempt_id'] ?? 'first') === ($mission['payload']['attempt_id'] ?? 'first');
            if ($input['operation'] === 'rotate' && (!$current || $vault['status'] !== 'active' || empty($vault['payload']['credential_id']))) { throw new MissionException('vault_rotation_unavailable'); }
            $job['payload']['current_attempt'] = $current;
            if ($current) {
                $mission['payload']['gateway_suspended'] = true;
                $mission['payload']['gateway_epoch'] = $job['id'];
                $mission['payload']['vault_operation_id'] = $job['id'];
                if ($input['operation'] !== 'rotate') { $mission['payload']['cancel_requested'] = true; }
                $this->store->save($mission, 'mission.gateway_suspended');
            }
            $job = $this->store->save($job);
            return ['id' => $job['id'], 'status' => $job['status']];
        });
    }

    private function reconcile(UserEntity $user, array $vault, array $mission, array $input, string $key): array
    {
        $fingerprint = MissionStore::fingerprint($input);
        $existing = $this->store->byKey('vault_reconciliation', $vault['workspace_id'], $user->getId() . ':' . $key);
        if ($existing) {
            if (($existing['payload']['fingerprint'] ?? '') !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            return ['id' => $existing['id'], 'status' => 'accepted'];
        }
        $field = $input['operation'] === 'reconcile_creation' ? 'creation_candidates' : 'credential_candidates';
        $target = $input['operation'] === 'reconcile_creation' ? 'provider_id' : 'credential_id';
        $candidate = (string) ($input['candidate_id'] ?? '');
        if ($vault['status'] !== 'reconciliation' || trim((string) ($input['evidence'] ?? '')) === ''
            || !in_array($candidate, array_column($vault['payload'][$field] ?? [], 'id'), true)) { throw new MissionException('vault_reconciliation_required', 422); }
        if ($target === 'credential_id' && empty($vault['payload']['provider_id'])) { throw new MissionException('vault_creation_requires_reconciliation'); }
        $decision = $this->store->create('vault_reconciliation', $vault['workspace_id'], (string) $user->getId(), $user->getId() . ':' . $key,
            ['vault_id' => $vault['id'], 'operation' => $input['operation'], 'candidate_id' => $candidate,
                'evidence' => mb_substr(trim((string) $input['evidence']), 0, 1000), 'fingerprint' => $fingerprint], $mission['id'], 'done');
        if (($decision['payload']['fingerprint'] ?? '') !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
        $vault['payload'][$target] = $candidate; unset($vault['payload'][$field], $vault['payload']['reconciliation_reason']);
        if ($target === 'credential_id') { $vault['payload']['token_fingerprint'] = ''; $vault['status'] = 'pending'; }
        else { $vault['status'] = empty($vault['payload']['credential_id']) ? 'pending' : 'active'; }
        $this->store->save($vault);
        foreach ($this->store->all('run', $mission['workspace_id'], $mission['id']) as $run) { $run['status'] = 'active'; $run['next_at'] = 0; $this->store->save($run); }
        return ['id' => $decision['id'], 'status' => 'accepted'];
    }
    public function dispatch(): void
    {
        foreach ($this->store->due('vault_operation') as $job) {
            $lease = $this->store->claim($job['id'], 120); if (!$lease) continue;
            try {
                $job = $this->store->get($job['id']);
                $mission = $this->store->get($job['parent_id'], $job['workspace_id']);
                $vault = $this->store->get($job['payload']['vault_id'], $job['workspace_id']);
                $client = \AgentWork\Domain\Provider::mission($mission) === \AgentWork\Domain\Provider::ANTHROPIC ? $this->claude : $this->client;
                if (!$client) { throw new MissionException('provider_adapter_unavailable'); }
                if ($vault['kind'] !== 'vault' || $vault['parent_id'] !== $mission['id']) { throw new MissionException('vault_not_found', 404); }
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
                    if (in_array($operation['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_reconciliation_before_vault'); }
                }
                if ($job['payload']['operation'] === 'rotate') {
                    if (($mission['payload']['vault_operation_id'] ?? '') !== $job['id'] || ($mission['payload']['attempt_id'] ?? 'first') !== ($vault['payload']['attempt_id'] ?? 'first')) {
                        $job['status'] = 'superseded'; $this->store->save($job); continue;
                    }
                    $token = $this->configuration->token($mission);
                    $client->request('POST', '/vaults/' . $this->client->id($vault['payload']['provider_id']) . '/credentials/' . $this->client->id($vault['payload']['credential_id']),
                        ['auth' => ['type' => 'static_bearer', 'token' => $token] + ($client === $this->claude ? ['mcp_server_url' => ($client->request('GET', '/vaults/' . $vault['payload']['provider_id'] . '/credentials/' . $vault['payload']['credential_id'])['auth']['mcp_server_url'] ?? throw new MissionException('vault_url_unavailable'))] : [])]);
                    $vault['payload']['token_fingerprint'] = hash('sha256', $token); $vault['payload']['rotated_at'] = time();
                    $this->store->save($vault);
                    $mission = $this->store->get($mission['id']);
                    if (($mission['payload']['vault_operation_id'] ?? '') === $job['id']) { $mission['payload']['gateway_suspended'] = false; $this->store->save($mission, 'mission.gateway_rotated'); }
                } else {
                    if (empty($vault['payload']['provider_id']) && ($vault['payload']['creation_started'] ?? false)) { throw new MissionException('vault_creation_requires_reconciliation'); }
                    if (!empty($vault['payload']['provider_id'])) {
                        $path = '/vaults/' . $this->client->id($vault['payload']['provider_id']);
                        if ($job['payload']['operation'] === 'revoke') {
                            if (empty($vault['payload']['credential_id']) && ($vault['payload']['credential_started'] ?? false)) { throw new MissionException('vault_credential_requires_reconciliation'); }
                            $path = !empty($vault['payload']['credential_id']) ? $path . '/credentials/' . $this->client->id($vault['payload']['credential_id']) : null;
                        }
                        if ($path !== null) {
                            try { $client->request('DELETE', $path); }
                            catch (MissionException $error) { if (!in_array($error->reason, ['agents_http_404', 'anthropic_http_404'], true)) throw $error; }
                        }
                    }
                    $vault['status'] = $job['payload']['operation'] === 'delete' ? 'deleted' : 'revoked';
                    $this->store->save($vault);
                }
                $job['status'] = 'done'; unset($job['payload']['error']); $this->store->save($job);
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']);
                $job['payload']['error'] = $error instanceof MissionException ? $error->reason : 'vault_operation_retry';
                $job['next_at'] = time() + 60; $this->store->save($job);
            } finally { $this->store->release($job['id'], $lease); }
        }
    }
}
