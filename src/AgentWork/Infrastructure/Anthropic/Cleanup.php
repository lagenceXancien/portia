<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Application\{MissionRetentionRules, MissionService};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
final class Cleanup
{
    public function __construct(private MissionStore $store, private ManagedAgentsClient $client, private SessionProvider $sessions, private ?WorkerBridge $worker = null) {}
    /**
     * A session serves the works of a conversation one after the other, and goes with the first of them to reach its
     * deadline: not under one still at work in it, nor before the time the last one must be kept.
     */
    private function assertLeft(array $mission, string $sessionId): void
    {
        $session = $this->store->sessionOf(
            ['payload' => ['session_id' => $sessionId] + $mission['payload']] + $mission,
        );
        if ($session === null || $session['parent_id'] === $mission['id']) {
            return;
        }
        try {
            $holder = $this->store->get($session['parent_id']);
        } catch (MissionException) {
            return;
        }
        $live = in_array($holder['status'], MissionService::LIVE, true);
        if ($live && empty($holder['payload']['provider_deleted_at'])) {
            throw new MissionException('session_in_use');
        }
        MissionRetentionRules::assertMinimum($holder, 'provider', time());
    }

    public function delete(array $mission): void
    {
        $this->worker?->cleanup($mission);
        foreach ($this->store->all('dream', $mission['workspace_id'], $mission['id']) as $row) {
            if (empty($row['payload']['remote_id'])) {
                if (!empty($row['payload']['started'])) { throw new MissionException('dream_creation_requires_reconciliation'); }
                continue;
            }
            $path = '/dreams/' . ManagedAgentsClient::id($row['payload']['remote_id']);
            $dream = $this->client->request('GET', $path);
            if (in_array($dream['status'], ['pending', 'running'], true)) { $this->client->request('POST', $path . '/cancel'); throw new MissionException('dream_stop_pending'); }
            $this->client->request('POST', $path . '/archive');
            if (!empty($dream['session_id'])) { $this->sessions->deleteSession($dream['session_id']); }
            // Dreams has archive but no permanent-delete endpoint; do not attest erasure of that remote record.
            if (($mission['payload']['privacy_status'] ?? '') === 'erasing') { throw new MissionException('anthropic_dream_permanent_deletion_unavailable'); }
        }
        $ids = array_filter([$mission['payload']['session_id'] ?? null]);
        foreach ($this->store->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
            if (!empty($attempt['payload']['session_id'])) { $ids[] = $attempt['payload']['session_id']; }
            elseif (!empty($attempt['payload']['session_creation_started'])) { throw new MissionException('session_creation_requires_reconciliation'); }
        }
        if ($ids === [] && !empty($mission['payload']['session_creation_started'])) { throw new MissionException('session_creation_requires_reconciliation'); }
        foreach (array_unique($ids) as $id) {
            $this->assertLeft($mission, $id);
            try { $this->sessions->deleteSession($id); }
            catch (MissionException $e) { if ($e->reason !== 'anthropic_http_404') { throw $e; } }
        }
        foreach ($this->store->all('provider_file', $mission['workspace_id'], $mission['id']) as $file) {
            if (isset($file['payload']['file_id'])) { $this->sessions->deleteFile($file['payload']['file_id']); }
            elseif (!empty($file['payload']['started'])) {
                // Envoi coupé : arrivé quand même, il se retrouve par son nom ; sinon il n'y a rien à supprimer.
                foreach ($this->sessions->uploadedFiles() as $candidate) {
                    if (($candidate['filename'] ?? '') === $file['payload']['name']) { $this->sessions->deleteFile($candidate['id']); }
                }
            }
        }
        $rows = iterator_to_array($this->store->all('provider_resource', $mission['workspace_id'], $mission['id']), false);
        $order = ['credential' => 0, 'agent' => 1, 'vault' => 2, 'environment' => 3];
        usort($rows, fn ($a, $b) => [($order[$a['payload']['kind']] ?? 4), ($a['payload']['key'] ?? '') === 'coordinator' ? 0 : 1] <=> [($order[$b['payload']['kind']] ?? 4), ($b['payload']['key'] ?? '') === 'coordinator' ? 0 : 1]);
        foreach ($rows as $row) {
            if ($row['status'] === 'deleted') { continue; }
            if (empty($row['payload']['remote']['id'])) {
                if (!empty($row['payload']['started'])) { throw new MissionException('provider_resource_creation_requires_reconciliation'); }
                continue;
            }
            $path = $row['payload']['path'] . '/' . ManagedAgentsClient::id($row['payload']['remote']['id']);
            // Un agent Claude ne se supprime pas, il s'archive (vu le 22/09).
            try { ($row['payload']['kind'] ?? '') === 'agent' ? $this->client->request('POST', $path . '/archive') : $this->client->request('DELETE', $path); }
            catch (MissionException $e) { if ($e->reason !== 'anthropic_http_404') { throw $e; } }
            $row['status'] = 'deleted'; $this->store->save($row);
        }
    }
}
