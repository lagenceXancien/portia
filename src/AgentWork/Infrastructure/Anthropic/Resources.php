<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;

/** Durable ownership of remote resources, including creations whose response was lost. */
final class Resources
{
    public function __construct(private MissionStore $store, private ManagedAgentsClient $client) {}
    public function ensure(array $mission, string $kind, string $path, array $body, string $key, string $nameField = 'name'): array
    {
        $row = $this->store->create('provider_resource', $mission['workspace_id'], $mission['owner_id'],
            Provider::ANTHROPIC . ':' . $mission['payload']['attempt_id'] . ':' . $kind . ':' . $key,
            ['provider' => Provider::ANTHROPIC, 'kind' => $kind, 'key' => $key, 'path' => $path, 'fingerprint' => MissionStore::fingerprint($body)], $mission['id']);
        if ($row['payload']['fingerprint'] !== MissionStore::fingerprint($body)) { throw new MissionException('provider_resource_configuration_changed'); }
        if (isset($row['payload']['remote'])) { return $row['payload']['remote']; }
        $body[$nameField] = 'avatawork-' . $row['id'];
        if ($row['payload']['started'] ?? false) {
            $matches = [];
            foreach ($this->client->pages($path) as $candidate) {
                if (($candidate[$nameField] ?? '') === $body[$nameField]) { $matches[] = $candidate; }
            }
            if (count($matches) !== 1) { throw new MissionException('provider_resource_creation_requires_reconciliation'); }
            $remote = $matches[0];
        } else {
            $row['payload']['started'] = true; $row = $this->store->save($row);
            try { $remote = $this->client->request('POST', $path, $body); }
            catch (\Throwable $e) {
                if (ManagedAgentsClient::rejected($e)) { $row['payload']['started'] = false; $this->store->save($row); }
                throw $e;
            }
        }
        ManagedAgentsClient::id($remote['id']);
        // Never persist credentials returned by a provider; references are sufficient.
        $row['payload']['remote'] = array_intersect_key($remote, array_flip(['id', 'version', 'name', 'display_name']));
        $row['status'] = 'done'; $this->store->save($row);
        return $row['payload']['remote'];
    }
    /**
     * Deletes, right away, the vault credentials a mission created under keys
     * starting with $prefix: a connection withdrawn from the workspace must not
     * leave its token with the provider until retention runs.
     */
    public function dropCredentials(array $mission, string $prefix): void
    {
        foreach ($this->store->all('provider_resource', $mission['workspace_id'], $mission['id']) as $row) {
            if (($row['payload']['kind'] ?? '') !== 'credential' || !str_starts_with((string) ($row['payload']['key'] ?? ''), $prefix)
                || $row['status'] === 'deleted' || empty($row['payload']['remote']['id'])) { continue; }
            try { $this->client->request('DELETE', $row['payload']['path'] . '/' . ManagedAgentsClient::id($row['payload']['remote']['id'])); }
            catch (MissionException $e) { if ($e->reason !== 'anthropic_http_404') { throw $e; } }
            $row['status'] = 'deleted'; $this->store->save($row);
        }
    }

    public function model(array $mission, string $requested): string
    {
        $row = $this->store->create('provider_model', $mission['workspace_id'], $mission['owner_id'],
            $mission['payload']['attempt_id'] . ':' . $requested, ['requested' => $requested, 'attempt_id' => $mission['payload']['attempt_id']], $mission['id']);
        if (!isset($row['payload']['resolved'])) {
            $model = $this->client->request('GET', '/models/' . ManagedAgentsClient::id($requested));
            $row['payload']['resolved'] = ManagedAgentsClient::id($model['id']); $this->store->save($row);
        }
        return $row['payload']['resolved'];
    }
    public function registerGatewayVault(array $mission, array $vault, array $credential): void
    {
        $this->store->create('vault', $mission['workspace_id'], $mission['owner_id'], Provider::ANTHROPIC . ':' . $mission['payload']['attempt_id'],
            ['provider' => Provider::ANTHROPIC, 'attempt_id' => $mission['payload']['attempt_id'], 'provider_id' => $vault['id'], 'credential_id' => $credential['id']], $mission['id'], 'active');
    }
    public function upload(array $mission, string $name, string $bytes): string
    {
        $hash = hash('sha256', $bytes);
        $row = $this->store->create('provider_file', $mission['workspace_id'], $mission['owner_id'],
            Provider::ANTHROPIC . ':' . $mission['id'] . ':' . $hash,
            ['provider' => Provider::ANTHROPIC, 'name' => 'avatawork-' . $mission['id'] . '-' . $hash . '-' . basename($name)], $mission['id']);
        if (isset($row['payload']['file_id'])) { return $row['payload']['file_id']; }
        $matches = [];
        if ($row['payload']['started'] ?? false) {
            foreach ($this->client->pages('/files') as $file) { if (($file['filename'] ?? '') === $row['payload']['name']) { $matches[] = $file; } }
            if (count($matches) > 1) { throw new MissionException('file_upload_requires_reconciliation'); }
        }
        // Un envoi coupé (23/09 : délai dépassé sur une connexion lente) n'a rien
        // laissé chez Anthropic : on le refait, au lieu de bloquer chaque reprise.
        if ($matches !== []) { $file = $matches[0]; }
        else {
            $row['payload']['started'] = true; $row = $this->store->save($row);
            $stream = fopen('php://temp', 'w+b');
            try { fwrite($stream, $bytes); rewind($stream); $file = $this->client->upload($stream, $row['payload']['name']); }
            catch (\Throwable $e) {
                if (ManagedAgentsClient::rejected($e)) { $row['payload']['started'] = false; $this->store->save($row); }
                throw $e;
            } finally { fclose($stream); }
        }
        $row['payload']['file_id'] = ManagedAgentsClient::id($file['id']);
        $row['status'] = 'done'; $this->store->save($row);
        return $row['payload']['file_id'];
    }
}
