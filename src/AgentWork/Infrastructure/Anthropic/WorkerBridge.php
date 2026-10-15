<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Application\{MissionAccess, MissionArtifacts};
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
final class WorkerBridge
{
    public function __construct(private MissionStore $store, private RuntimeProfile $runtime, private MissionAccess $access,
        private PrivateStorageInterface $storage, private MissionArtifacts $artifacts) {}
    public function stage(array $mission, array $file): void
    {
        if (($file['type'] ?? '') !== 'inline') { throw new MissionException('self_hosted_input_requires_local_bytes', 422); }
        $bytes = base64_decode($file['data'], true);
        if ($bytes === false || strlen($bytes) > 52428800) { throw new MissionException('invalid_worker_input', 422); }
        $name = MissionArtifacts::objectName(basename($file['path']), 'input.bin');
        $hash = hash('sha256', $bytes);
        $row = $this->store->create('worker_input', $mission['workspace_id'], $mission['owner_id'], $mission['payload']['attempt_id'] . ':' . $name . ':' . $hash,
            ['name' => $name, 'sha256' => $hash, 'attempt_id' => $mission['payload']['attempt_id']], $mission['id']);
        $path = 'missions/' . $mission['workspace_id'] . '/staging/' . $row['id'];
        $this->storage->write($path, $bytes);
        $row['payload']['object_key'] = $path; $row['status'] = 'ready'; $this->store->save($row);
    }
    public function authorize(string $session, string $bearer): array
    {
        $mapping = $this->store->byKey('provider_session', 'provider', Provider::resourceKey(Provider::ANTHROPIC, ManagedAgentsClient::id($session)));
        if (!$mapping) { throw new MissionException('worker_session_not_ready', 409); }
        $mission = $this->store->get($mapping['parent_id']);
        $workerSession = $this->store->byKey('worker_session', $mission['workspace_id'], $session);
        $env = $workerSession['payload']['environment'] ?? $mission['payload']['configuration']['profile']['environment'] ?? [];
        $purging = !empty($workerSession['payload']['cleanup_requested']);
        $registration = $this->runtime->get('anthropic_workers', [])[$env['environment_id'] ?? ''] ?? [];
        $secretName = $registration['secret_env'] ?? '';
        if (!preg_match('/^AGENT_WORK_WORKER_[A-Z0-9_]+$/D', $secretName)) { throw new MissionException('worker_not_registered', 403); }
        $secret = (string) env($secretName, '');
        if (strlen($secret) < 32 || !hash_equals($secret, $bearer) || ($env['type'] ?? '') !== 'anthropic_self_hosted'
            || !in_array($mission['workspace_id'], $registration['workspace_ids'] ?? [], true) || (!$purging && $mission['payload']['session_id'] !== $session)) { throw new MissionException('worker_not_authorized', 403); }
        if (!$purging) { $this->access->audience($mission); }
        $workerSession ??= $this->store->create('worker_session', $mission['workspace_id'], $mission['owner_id'], $session,
            ['session_id' => $session, 'environment' => $env, 'attempt_id' => $mission['payload']['attempt_id']], $mission['id'], 'active');
        $mission['worker_session'] = $workerSession;
        return $mission;
    }
    public function manifest(array $mission): array
    {
        if (!empty($mission['worker_session']['payload']['cleanup_requested'])) { return ['cleanup_requested' => true, 'attempt_id' => $mission['worker_session']['payload']['attempt_id']]; }
        if (!empty($mission['payload']['context_revoked'])) { throw new MissionException('context_access_revoked', 403); }
        $inputs = [];
        foreach ($this->store->all('worker_input', $mission['workspace_id'], $mission['id']) as $row) {
            if ($row['status'] === 'ready' && $row['payload']['attempt_id'] === $mission['payload']['attempt_id']) { $inputs[] = ['id' => $row['id'], 'name' => $row['payload']['name'], 'sha256' => $row['payload']['sha256']]; }
        }
        return ['worker_image' => $mission['payload']['configuration']['profile']['environment']['worker_image'], 'attempt_id' => $mission['payload']['attempt_id'], 'files' => $inputs,
            'cancelled' => !empty($mission['payload']['cancel_requested']) || in_array($mission['status'], ['succeeded', 'cancelled', 'failed'], true)];
    }
    public function input(array $mission, string $id): string
    {
        if (!empty($mission['worker_session']['payload']['cleanup_requested'])) { throw new MissionException('worker_cleanup_in_progress', 409); }
        $row = $this->store->get($id, $mission['workspace_id']);
        if ($row['kind'] !== 'worker_input' || $row['parent_id'] !== $mission['id'] || ($row['payload']['attempt_id'] ?? '') !== $mission['payload']['attempt_id']) { throw new MissionException('worker_input_not_found', 404); }
        return $this->storage->read($row['payload']['object_key']);
    }
    public function output(array $mission, array $input): array
    {
        if (!empty($mission['worker_session']['payload']['cleanup_requested'])) { throw new MissionException('worker_cleanup_in_progress', 409); }
        if (($input['attempt_id'] ?? '') !== $mission['payload']['attempt_id']) { throw new MissionException('worker_attempt_changed', 409); }
        $bytes = base64_decode($input['data'] ?? '', true); $name = $input['name'] ?? '';
        if ($bytes === false || strlen($bytes) > 52428800 || !is_string($name) || !preg_match('/^[A-Za-z0-9_.-]{1,150}$/D', $name) || $name === '.' || $name === '..') { throw new MissionException('invalid_worker_output', 422); }
        $row = $this->artifacts->rendered($mission, 'worker:' . $mission['payload']['attempt_id'] . ':' . $name . ':' . hash('sha256', $bytes), $name, $bytes);
        return ['id' => $row['id'], 'status' => $row['status']];
    }
    public function started(array $mission, array $input): array
    {
        if (($input['attempt_id'] ?? '') !== $mission['payload']['attempt_id'] || !empty($mission['worker_session']['payload']['cleanup_requested'])) { throw new MissionException('worker_attempt_changed', 409); }
        $work = ManagedAgentsClient::id($input['work_id'] ?? ''); $row = $mission['worker_session'];
        if (($row['payload']['work_id'] ?? '') !== $work) {
            $mission['payload']['worker_outputs_complete'] = false; unset($mission['worker_session']); $this->store->save($mission);
            $row['payload']['work_id'] = $work; $this->store->save($row);
        }
        return ['status' => 'ready'];
    }
    public function completed(array $mission, array $input): array
    {
        if (!empty($mission['worker_session']['payload']['cleanup_requested'])) { throw new MissionException('worker_cleanup_in_progress', 409); }
        if (($input['attempt_id'] ?? '') !== $mission['payload']['attempt_id']) { throw new MissionException('worker_attempt_changed', 409); }
        $mission['payload']['worker_outputs_complete'] = true; unset($mission['worker_session']); $this->store->save($mission); return ['status' => 'done'];
    }
    public function purged(array $mission, array $input): array
    {
        $row = $mission['worker_session'];
        if (empty($row['payload']['cleanup_requested']) || ($input['attempt_id'] ?? '') !== $row['payload']['attempt_id']) { throw new MissionException('worker_cleanup_not_requested', 409); }
        $row['status'] = 'deleted'; $row['payload']['purged_at'] = time(); $this->store->save($row);
        return ['status' => 'done'];
    }
    public function cleanup(array $mission): void
    {
        $pending = false;
        foreach ($this->store->all('worker_session', $mission['workspace_id'], $mission['id']) as $session) {
            if ($session['status'] === 'deleted') { continue; }
            $session['payload']['cleanup_requested'] = true; $this->store->save($session); $pending = true;
        }
        if ($pending) { throw new MissionException('self_hosted_cleanup_pending'); }
        foreach ($this->store->all('worker_input', $mission['workspace_id'], $mission['id']) as $row) {
            if (isset($row['payload']['object_key'])) { $this->storage->delete($row['payload']['object_key']); }
            $this->store->delete($row['id']);
        }
    }
}
