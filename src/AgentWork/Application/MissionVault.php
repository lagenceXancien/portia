<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
/**
 * One OpenAI vault per attempt and server: the Avatawork mission gateway's
 * token, or the credential of an MCP connection the mission's workspace chose.
 */
final class MissionVault
{
    public function __construct(private MissionStore $store, private AgentsClient $client) {}
    public function ensure(array $mission, string $gatewayUrl, #[\SensitiveParameter] string $token, string $server = ''): string
    {
        $attempt = $mission['payload']['attempt_id'] ?? 'first';
        $row = $this->store->create('vault', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $attempt . ($server === '' ? '' : ':' . $server),
            ['attempt_id' => $attempt, 'gateway_url' => $gatewayUrl], $mission['id']);
        if ($row['payload']['gateway_url'] !== $gatewayUrl) { throw new MissionException('vault_gateway_changed'); }
        if (empty($row['payload']['provider_id'])) {
            if ($row['payload']['creation_started'] ?? false) {
                $matches = [];
                foreach ($this->client->pages('/vaults') as $vault) { if (($vault['metadata']['avatawork_vault'] ?? '') === $row['id']) { $matches[] = $vault; } }
                if (count($matches) !== 1) {
                    $row['status'] = 'reconciliation'; $row['payload']['reconciliation_reason'] = $matches === [] ? 'no_candidate' : 'ambiguous_candidates';
                    $row['payload']['creation_candidates'] = array_map(fn (array $candidate) => ['id' => isset($candidate['id']) ? $this->client->id((string) $candidate['id']) : null,
                        'name' => $candidate['name'] ?? null, 'created_at' => $candidate['created_at'] ?? null], $matches);
                    $this->store->save($row); throw new MissionException('vault_creation_requires_reconciliation');
                }
                $remote = $matches[0];
            } else {
                $row['payload']['creation_started'] = true; $row = $this->store->save($row);
                $remote = $this->client->request('POST', '/vaults', ['name' => 'Avatawork mission gateway', 'metadata' => ['avatawork_vault' => $row['id']]]);
            }
            $row['payload']['provider_id'] = $this->client->id($remote['id']); unset($row['payload']['creation_candidates'], $row['payload']['reconciliation_reason']);
            $row['status'] = 'pending'; $row = $this->store->save($row);
        }
        $path = '/vaults/' . $row['payload']['provider_id'] . '/credentials';
        if (empty($row['payload']['credential_id'])) {
            if ($row['payload']['credential_started'] ?? false) {
                $matches = iterator_to_array($this->client->pages($path), false);
                $matches = array_values(array_filter($matches, fn (array $candidate) => ($candidate['auth']['mcp_server_url'] ?? '') === $gatewayUrl));
                if (count($matches) !== 1) {
                    $row['status'] = 'reconciliation'; $row['payload']['reconciliation_reason'] = $matches === [] ? 'no_candidate' : 'ambiguous_candidates';
                    $row['payload']['credential_candidates'] = array_map(fn (array $candidate) => ['id' => isset($candidate['id']) ? $this->client->id((string) $candidate['id']) : null,
                        'name' => $candidate['name'] ?? null, 'created_at' => $candidate['created_at'] ?? null], $matches);
                    $this->store->save($row); throw new MissionException('vault_credential_requires_reconciliation');
                }
                $credential = $matches[0];
            } else {
                $row['payload']['credential_started'] = true; $row = $this->store->save($row);
                $credential = $this->client->request('POST', $path, ['name' => 'Mission gateway only', 'auth' => ['type' => 'static_bearer', 'mcp_server_url' => $gatewayUrl, 'token' => $token]]);
            }
            $row['payload']['credential_id'] = $this->client->id($credential['id']); $row['payload']['token_fingerprint'] = '';
            unset($row['payload']['credential_candidates'], $row['payload']['reconciliation_reason']);
            $row['status'] = 'active'; $row = $this->store->save($row);
        }
        if (($row['payload']['token_fingerprint'] ?? '') !== hash('sha256', $token)) {
            // Replacing a credential with the same deterministic token is safe after a lost acknowledgement.
            $this->client->request('POST', $path . '/' . $row['payload']['credential_id'], ['auth' => ['type' => 'static_bearer', 'token' => $token]]);
            $row['payload']['token_fingerprint'] = hash('sha256', $token); $row['payload']['rotated_at'] = time(); $this->store->save($row);
        }
        return $row['payload']['provider_id'];
    }
}
