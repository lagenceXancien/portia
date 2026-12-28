<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\AgentMcpException;
use AgentWork\Domain\AppStateException;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\ClientAuthMethod;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\ToolGroup;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\ClientRegistrar;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Shared\Domain\ValueObjects\Id;
use Throwable;

/**
 * The 5.1 connectors as our Agents use them (k05): the person's own
 * connections, resolved when a mission starts and checked again at every
 * session. Missions run on the provider's MCP connector (Claude, OpenAI),
 * which takes a bearer token or OAuth tokens it can renew itself; a
 * connector that needs other request headers is not offered to an Agent.
 */
final class McpForAgents
{
    private const PROVIDERS = ['anthropic_managed_agents', 'openai_agents'];

    public function __construct(
        private readonly ConnectionRepositoryInterface $connections,
        private readonly CredentialStore $credentials,
        private readonly ClientRegistrar $registrar,
        private readonly ConnectorPolicy $policy,
    ) {
    }

    /**
     * The connections an Agent takes along when this person launches it. One
     * that needs signing in again sits out, and the Agent is told why.
     *
     * @param list<array{id:string,name:string,reason:string}> $leftOut
     * @return list<array{id:string,name:string}>
     */
    public function forMission(string $workspaceId, string $userId, string $agentId, string $provider, array &$leftOut = []): array
    {
        $chosen = [];
        foreach ($this->usable($workspaceId, $userId, $agentId) as $connection) {
            $id = (string) $connection->getId()->getValue();
            $name = (string) $connection->getConnector()->getName()->value;
            if (!in_array($provider, self::PROVIDERS, true)) {
                throw new AgentMcpException('mcp_connection_provider_unsupported', 422, ['connection_id' => $id]);
            }

            try {
                $this->credential($connection);
            } catch (AgentMcpException $e) {
                if ($e->reason !== 'mcp_connection_auth_required') {
                    throw new AgentMcpException($e->reason, $e->status, ['connection_id' => $id]);
                }
                $leftOut[] = ['id' => $id, 'name' => $name, 'reason' => $e->reason];
                continue;
            }

            if ($this->policies($connection) !== []) {
                $chosen[] = ['id' => $id, 'name' => $name];
            }
        }

        return $chosen;
    }

    /**
     * The launch's connections, checked again each time a session is built
     * or a tick runs: still there, usable, in the mission's workspace, its
     * owner's, open to its Agent. A connection acts as the person who
     * connected it, so a mission shared with others cannot carry it.
     *
     * @return list<array{id:string,name:string,url:string,credential:array<string,mixed>,policies:array<string,string>,read_only:list<string>}>
     */
    public function forSession(array $mission): array
    {
        $out = [];
        $agentId = (string) ($mission['payload']['configuration']['agent_definition_id'] ?? '');
        foreach ($mission['payload']['configuration']['mcp_connections'] ?? [] as $chosen) {
            $id = (string) ($chosen['id'] ?? '');
            $details = ['connection_id' => $id];
            $connection = $this->find($id);

            if (
                !$connection
                || !$this->opensTo($connection, (string) $mission['workspace_id'], $agentId)
                || (string) $connection->getUser()->getId()->getValue() !== (string) $mission['owner_id']
            ) {
                throw new AgentMcpException('mcp_connection_revoked', 403, $details);
            }

            if (!empty($mission['payload']['collaborators'])) {
                throw new AgentMcpException('mcp_connection_audience_forbidden', 403, $details);
            }

            try {
                $credential = $this->credential($connection);
            } catch (AgentMcpException $e) {
                // A sign-in to redo is the person's to fix, not a reason to
                // stop the work: the connection sits out (27/09).
                if ($e->reason === 'mcp_connection_auth_required') {
                    continue;
                }
                throw new AgentMcpException($e->reason, $e->status, $details);
            }

            $readOnly = [];
            foreach ($connection->getTools() as $tool) {
                if ($tool->getGroup() === ToolGroup::READ_ONLY) {
                    $readOnly[] = (string) $tool->getRemoteName()->value;
                }
            }

            $out[] = [
                'id' => $id,
                'name' => (string) $connection->getConnector()->getName()->value,
                'url' => (string) $connection->getConnector()->getServerUrl()->value,
                'credential' => $credential,
                'policies' => (new WitnessRule())->apply($mission, $this->policies($connection)),
                'read_only' => $readOnly,
            ];
        }

        return $out;
    }

    /**
     * The names of the connections an Agent will have when this person
     * launches it ("Uses: …").
     *
     * @return list<string>
     */
    public function namesForAgent(string $workspaceId, string $userId, string $agentId): array
    {
        return array_map(
            static fn (ConnectionEntity $c): string => (string) $c->getConnector()->getName()->value,
            $this->usable($workspaceId, $userId, $agentId)
        );
    }

    /**
     * The servers an Agent would find with this person's connections, those to sign in again included (28/12).
     *
     * @return list<array{name:string,state:string}>
     */
    public function statesForAgent(string $workspaceId, string $userId, string $agentId): array
    {
        $states = [];
        $mine = $this->connections->filterByWorkspace(new Id($workspaceId))->filterByUser(new Id($userId));
        foreach ($mine as $connection) {
            $connector = $connection->getConnector();
            if ($connection->getStatus() !== Status::ACTIVE || !$this->agentAllowed($connector, $agentId)) {
                continue;
            }
            $isOpen = $this->policy->isAvailable($connection->getWorkspace(), $connection->getUser())
                && $this->policy->allows($connection->getWorkspace(), $connector);
            $states[] = ['name' => (string) $connector->getName()->value, 'state' => match (true) {
                !$isOpen => AppStateException::PLAN,
                !$connection->isUsable() => AppStateException::EXPIRED,
                default => 'connected',
            }];
        }

        return $states;
    }

    /** @return list<ConnectionEntity> */
    private function usable(string $workspaceId, string $userId, string $agentId): array
    {
        $out = [];
        $connections = $this->connections
            ->filterByWorkspace(new Id($workspaceId))
            ->filterByUser(new Id($userId));

        foreach ($connections as $connection) {
            if ($this->opensTo($connection, $workspaceId, $agentId)) {
                $out[] = $connection;
            }
        }

        return $out;
    }

    /**
     * Usable, allowed by the plan, in this workspace, and open to the Agent.
     */
    private function opensTo(ConnectionEntity $connection, string $workspaceId, string $agentId): bool
    {
        $workspace = $connection->getWorkspace();

        return $connection->isUsable()
            && (string) $workspace->getId()->getValue() === $workspaceId
            && $this->policy->isAvailable($workspace, $connection->getUser())
            && $this->policy->allows($workspace, $connection->getConnector())
            && $this->agentAllowed($connection->getConnector(), $agentId);
    }

    /** Those who manage a workspace's connector can open it to some Agents only. */
    private function agentAllowed(ConnectorEntity $connector, string $agentId): bool
    {
        return $connector->opensToAgent($agentId);
    }

    /**
     * Tool name => allow|ask|block, as the person set them. A tool the server
     * describes in a way that cannot be used is blocked.
     *
     * @return array<string,string>
     */
    private function policies(ConnectionEntity $connection): array
    {
        $out = [];
        foreach ($connection->getTools() as $tool) {
            $out[(string) $tool->getRemoteName()->value] = !$tool->getValidity()->isValid
                ? 'block'
                : match ($tool->getPermission()) {
                    Permission::ALWAYS => 'allow',
                    Permission::ASK => 'ask',
                    Permission::NEVER => 'block',
                };
        }

        return $out;
    }

    /**
     * What the provider's vault takes: nothing, a bearer token, or OAuth
     * tokens with what renewing them needs (Claude renews them itself during
     * a long mission, decided 24/09).
     *
     * @return array<string,mixed>
     * @throws AgentMcpException
     */
    private function credential(ConnectionEntity $connection): array
    {
        try {
            $endpoint = $this->credentials->endpoint($connection);
        } catch (SignInRequiredException) {
            throw new AgentMcpException('mcp_connection_auth_required', 401);
        } catch (OAuthException) {
            throw new AgentMcpException('mcp_oauth_token_failed', 502);
        }

        $headers = $endpoint->headers;
        if ($headers === []) {
            return ['type' => 'none'];
        }

        $authorization = $headers['Authorization'] ?? null;
        if (count($headers) !== 1 || !is_string($authorization) || !str_starts_with($authorization, 'Bearer ')) {
            // Any other request header: the providers' MCP connectors cannot send it.
            throw new AgentMcpException('mcp_connection_provider_unsupported', 422);
        }

        $token = substr($authorization, 7);
        $credential = $this->credentials->read($connection);
        if (!$connection->getConnector()->usesOAuth() || !$credential->isSignedIn() || $credential->context === null) {
            return ['type' => 'bearer', 'token' => $token];
        }

        $tokens = $credential->tokens;
        try {
            $client = $this->registrar->recall($credential->context, $connection->getConnector());
        } catch (Throwable) {
            $client = null;
        }

        return [
            'type' => 'oauth',
            'token' => $token,
            'expires_at' => $tokens?->expiresAt,
            'refresh_token' => $client ? $tokens?->refreshToken : null,
            'client_id' => $client ? (string) $client->clientId->value : null,
            'client_secret' => $client && $client->authMethod !== ClientAuthMethod::NONE ? $client->secret : null,
            'token_endpoint' => $credential->context->tokenEndpoint(),
        ];
    }

    private function find(string $id): ?ConnectionEntity
    {
        if ($id === '') {
            return null;
        }

        try {
            return $this->connections->ofId(new Id($id));
        } catch (ConnectionNotFoundException | Throwable) {
            return null;
        }
    }
}
