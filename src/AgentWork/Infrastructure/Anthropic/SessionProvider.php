<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Application\Provider\SessionProviderInterface;
use AgentWork\Domain\{Provider, MissionException};
final class SessionProvider implements SessionProviderInterface
{
    public function __construct(private ManagedAgentsClient $client) {}
    public function provider(): string { return Provider::ANTHROPIC; }
    public function session(string $id): array { return $this->client->request('GET', '/sessions/' . ManagedAgentsClient::id($id)); }
    public function stopped(string $id): bool
    {
        $s = $this->session($id);
        return in_array($s['status'] ?? '', ['idle', 'terminated'], true)
            && (EventHistory::stopReason(iterator_to_array($this->client->pages('/sessions/' . ManagedAgentsClient::id($id) . '/events', ['order' => 'asc']), false))['type'] ?? '') !== 'requires_action';
    }
    public function interrupt(string $id, string $key): void
    {
        if (in_array($this->session($id)['status'] ?? '', ['idle', 'terminated'], true)) { return; }
        $this->client->request('POST', '/sessions/' . ManagedAgentsClient::id($id) . '/events', ['events' => [['type' => 'user.interrupt']]]);
    }
    public function deleteSession(string $id): void
    {
        if (!in_array($this->session($id)['status'] ?? '', ['idle', 'terminated'], true)) { $this->interrupt($id, 'cleanup'); throw new MissionException('provider_stop_pending'); }
        $this->remove('/sessions/' . ManagedAgentsClient::id($id));
    }
    public function files(string $session): iterable
    {
        foreach ($this->client->pages('/files', ['scope_id' => ManagedAgentsClient::id($session)]) as $file) {
            if (($file['downloadable'] ?? false) !== true) { continue; }
            yield ['id' => $file['id'], 'path' => $file['filename'], 'size_bytes' => $file['size_bytes']];
        }
    }
    public function downloadArtifact(string $session, string $id) { return $this->client->download('GET', '/files/' . ManagedAgentsClient::id($id) . '/content'); }
    public function upload($stream, string $name): array { return $this->client->upload($stream, $name); }
    public function uploadedFiles(): iterable { return $this->client->pages('/files'); }
    public function deleteFile(string $id): void { $this->remove('/files/' . ManagedAgentsClient::id($id)); }
    private function remove(string $path): void { try { $this->client->request('DELETE', $path); } catch (MissionException $e) { if ($e->reason !== 'anthropic_http_404') { throw $e; } } }
}
