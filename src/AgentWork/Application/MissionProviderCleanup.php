<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
final class MissionProviderCleanup
{
    public function __construct(private MissionStore $store, private AgentsClient $client, private ?\AgentWork\Infrastructure\Anthropic\Cleanup $claude = null) {}
    public function delete(array $mission): void
    {
        if (\AgentWork\Domain\Provider::mission($mission) === \AgentWork\Domain\Provider::ANTHROPIC) {
            if (!$this->claude) { throw new MissionException('provider_adapter_unavailable'); }
            $this->claude->delete($mission); return;
        }
        $sessions = [];
        if (!empty($mission['payload']['session_id'])) { $sessions[] = $mission['payload']['session_id']; }
        foreach ($this->store->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
            if (!empty($attempt['payload']['session_id'])) { $sessions[] = $attempt['payload']['session_id']; }
            elseif ($attempt['payload']['session_creation_started'] ?? false) { throw new MissionException('session_creation_requires_reconciliation'); }
        }
        if ($sessions === [] && ($mission['payload']['session_creation_started'] ?? false)) { throw new MissionException('session_creation_requires_reconciliation'); }
        foreach (array_unique($sessions) as $sid) { $this->remove('/agents/sessions/' . $this->client->id($sid)); }
        foreach ($this->store->all('provider_file', $mission['workspace_id'], $mission['id']) as $file) {
            if (!empty($file['payload']['file_id'])) { $this->remove('/files/' . $this->client->id($file['payload']['file_id'])); }
            elseif ($file['payload']['started'] ?? false) {
                foreach ($this->client->pages('/files', ['purpose' => 'user_data']) as $candidate) {
                    if (($candidate['filename'] ?? '') === $file['payload']['name']) { $this->remove('/files/' . $this->client->id($candidate['id'])); }
                }
            }
        }
        foreach ($this->store->all('vault', $mission['workspace_id'], $mission['id']) as $vault) {
            if (!empty($vault['payload']['provider_id'])) { $this->remove('/vaults/' . $this->client->id($vault['payload']['provider_id'])); }
            elseif ($vault['payload']['creation_started'] ?? false) { throw new MissionException('vault_creation_requires_reconciliation'); }
        }
    }
    private function remove(string $path): void
    {
        try { $this->client->request('DELETE', $path); }
        catch (MissionException $e) { if ($e->reason !== 'agents_http_404') { throw $e; } }
    }
}
