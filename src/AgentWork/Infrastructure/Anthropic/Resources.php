<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;

/** Durable ownership of remote resources, including creations whose response was lost. */
final class Resources
{
    public function __construct(private MissionStore $store, private ManagedAgentsClient $client) {}

    /** The attempt that opened the session: a work that goes on in it finds there what was created for it. */
    private static function opener(array $mission): string
    {
        return $mission['payload']['session_base']['attempt_id'] ?? $mission['payload']['attempt_id'];
    }

    public function ensure(array $mission, string $kind, string $path, array $body, string $key, string $nameField = 'name'): array
    {
        $made = MissionStore::fingerprint($body);
        // The settings of an agent may change before its session opens, its mode first: another takes its place, and
        // both are put away with the work.
        $name = $kind === 'agent' ? $key . ':' . $made : $key;
        $payload = ['provider' => Provider::ANTHROPIC, 'kind' => $kind, 'key' => $key, 'path' => $path];
        $row = $this->store->create(
            'provider_resource',
            $mission['workspace_id'],
            $mission['owner_id'],
            Provider::ANTHROPIC . ':' . self::opener($mission) . ':' . $kind . ':' . $name,
            $payload + ['fingerprint' => $made],
            $mission['id'],
        );
        if ($row['payload']['fingerprint'] !== $made) {
            if ($kind !== 'credential' || !isset($row['payload']['remote'])) {
                throw new MissionException('provider_resource_configuration_changed');
            }
            $this->renew($row, $body);
        }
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
    /** A key renewed since the session opened takes the place of the old one in its vault. */
    private function renew(array $row, array $body): void
    {
        $auth = array_intersect_key($body['auth'], array_flip(['type', 'token', 'access_token', 'expires_at']));
        if (isset($body['auth']['refresh'])) {
            // The client and the address a key was issued for never change with it.
            $auth['refresh'] = array_diff_key($body['auth']['refresh'], array_flip(['client_id', 'token_endpoint']));
            if (($auth['refresh']['token_endpoint_auth']['type'] ?? '') === 'none') {
                unset($auth['refresh']['token_endpoint_auth']);
            }
        }
        $path = $row['payload']['path'] . '/' . ManagedAgentsClient::id($row['payload']['remote']['id']);
        $this->client->request('POST', $path, ['auth' => $auth]);
        $row['payload']['fingerprint'] = MissionStore::fingerprint($body);
        $this->store->save($row);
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
        $opener = self::opener($mission);
        $row = $this->store->create('provider_model', $mission['workspace_id'], $mission['owner_id'],
            $opener . ':' . $requested, ['requested' => $requested, 'attempt_id' => $opener], $mission['id']);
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
