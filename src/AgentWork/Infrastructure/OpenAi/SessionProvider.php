<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\OpenAi;
use AgentWork\Application\Provider\SessionProviderInterface;
use AgentWork\Domain\Provider;
use AgentWork\Domain\MissionException;
final class SessionProvider implements SessionProviderInterface
{
    public function __construct(private AgentsClient $client) {}
    public function provider(): string { return Provider::OPENAI; }
    public function session(string $id): array { return $this->client->session($id); }
    public function stopped(string $id): bool
    {
        // Une session supprimée à la fin du travail n'exécute plus rien.
        try { $s = $this->session($id); }
        catch (MissionException $e) { if ($e->reason === 'agents_http_404') { return true; } throw $e; }
        if (!in_array($s['status'] ?? '', ['idle', 'failed'], true) || !empty($s['required_actions'])) { return false; }
        foreach ($this->client->pages('/agents/sessions/' . $this->client->id($id) . '/turns') as $turn) {
            if (!in_array($turn['status'] ?? '', ['completed', 'failed', 'cancelled'], true)) { return false; }
        }
        return true;
    }
    public function interrupt(string $id, string $key): void { $this->client->events($id, [['type' => 'agent.session.input.cancel']], $key); }
    public function deleteSession(string $id): void { $this->remove('/agents/sessions/' . $this->client->id($id)); }
    public function files(string $session): iterable { return $this->client->pages('/agents/sessions/' . $this->client->id($session) . '/artifacts'); }
    public function downloadArtifact(string $session, string $id) { return $this->client->download('GET', '/agents/sessions/' . $this->client->id($session) . '/artifacts/' . $this->client->id($id) . '/content'); }
    public function upload($stream, string $name): array { return $this->client->upload($stream, $name); }
    public function uploadedFiles(): iterable { return $this->client->pages('/files', ['purpose' => 'user_data']); }
    public function deleteFile(string $id): void { $this->remove('/files/' . $this->client->id($id)); }
    private function remove(string $path): void { try { $this->client->request('DELETE', $path); } catch (MissionException $e) { if ($e->reason !== 'agents_http_404') { throw $e; } } }
}
