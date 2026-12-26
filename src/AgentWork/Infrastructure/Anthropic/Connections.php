<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Domain\MissionException;
use AgentWork\Application\McpForAgents;
use AgentWork\Domain\AgentMcpException;
/** The person's connectors (5.1), resolved when the mission starts; prompts and profiles never carry secrets. */
final class Connections
{
    public function __construct(private Resources $resources, private ?McpForAgents $workspaceMcp = null) {}
    public function assertAccess(array $mission): void
    {
        $this->workspaceConnections($mission);
    }
    public function mcp(array $mission): array
    {
        $result = ['servers' => [], 'tools' => [], 'vaults' => [], 'labels' => []];
        $mode = $mission['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT;
        foreach ($this->offered($mission) as $name => $c) {
            if ($c['credential']['type'] !== 'none') {
                $vault = $this->resources->ensure($mission, 'vault', '/vaults', [], $name, 'display_name');
                $this->resources->ensure($mission, 'credential', '/vaults/' . $vault['id'] . '/credentials', ['auth' => self::credential($c)], $name, 'display_name');
                $result['vaults'][] = $vault['id'];
            }
            $result['labels'][$name] = $c['name'];
            $configs = self::toolConfigs($c['policies'], $c['read_only'], $mode);
            $result['servers'][] = ['type' => 'url', 'name' => $name, 'url' => $c['url']];
            $result['tools'][] = ['type' => 'mcp_toolset', 'mcp_server_name' => $name, 'default_config' => ['enabled' => false], 'configs' => $configs];
        }
        return $result;
    }

    /** Whether a connection's tool only reads, as the workspace declared it. */
    public function readsOnly(array $mission, string $server, string $tool): bool
    {
        return in_array($tool, $this->offered($mission)[$server]['read_only'] ?? [], true);
    }

    /** What a session keeps of its connections from its opening: which ones, and the owner of each key; no secret. */
    public function identities(array $mission): array
    {
        return array_map(static fn (array $offer): array => [
            $offer['id'],
            $offer['name'],
            $offer['url'],
            $offer['credential']['type'],
            $offer['credential']['client_id'] ?? null,
            $offer['credential']['token_endpoint'] ?? null,
        ], $this->offered($mission));
    }

    /** @return array<string,array<string,mixed>> by server name; one whose every tool is blocked is not offered */
    private function offered(array $mission): array
    {
        $offered = [];
        foreach ($this->workspaceConnections($mission) as $i => $c) {
            if (array_diff($c['policies'], ['block']) !== []) {
                $offered['mcp_' . $i] = $c;
            }
        }

        return $offered;
    }

    /**
     * A tool's policy set by the workspace, crossed with the mission's mode.
     * Blocked (or awaiting review) never runs, not even in bypass; while
     * planning, what is not a reading asks and the runner refuses it; « ask »
     * waits for a person unless the person chose to let everything through.
     * The mode never takes a tool away: a list that changes makes Claude read
     * the whole conversation again at full price, a policy does not (24/12).
     *
     * @param array<string,string> $policies name => allow|ask|block
     * @param list<string> $readOnly
     * @return list<array{name:string,enabled:bool,permission_policy?:array{type:string}}>
     */
    public static function toolConfigs(array $policies, array $readOnly, string $mode): array
    {
        $configs = [];
        foreach ($policies as $tool => $policy) {
            $enabled = $policy !== 'block';
            $writes = $mode === AuthorizationMode::PLAN && !in_array($tool, $readOnly, true);
            // « confirm » (WitnessRule, a routine) asks even in bypass: the run waits for its owner.
            $full = in_array($mode, [AuthorizationMode::BYPASS, AuthorizationMode::ACCEPT_EDITS], true);
            $type = !$writes && ($policy === 'allow' || ($policy === 'ask' && $full)) ? 'always_allow' : 'always_ask';
            $configs[] = ['name' => (string) $tool, 'enabled' => $enabled] + ($enabled ? ['permission_policy' => ['type' => $type]] : []);
        }
        return $configs;
    }

    /** Claude's vault carries MCP credentials as a bearer token or OAuth; nothing else. */
    private static function credential(array $c): array
    {
        return match ($c['credential']['type']) {
            'bearer' => ['type' => 'static_bearer', 'mcp_server_url' => $c['url'], 'token' => $c['credential']['token']],
            // Claude renews the token itself during a long mission (decided 24/09): the
            // refresh token, and the client secret if any, go to this attempt's vault only.
            'oauth' => ['type' => 'mcp_oauth', 'mcp_server_url' => $c['url'], 'access_token' => $c['credential']['token']]
                + ($c['credential']['expires_at'] ? ['expires_at' => gmdate('Y-m-d\TH:i:s\Z', $c['credential']['expires_at'])] : [])
                + ($c['credential']['refresh_token'] ? ['refresh' => ['refresh_token' => $c['credential']['refresh_token'], 'client_id' => $c['credential']['client_id'],
                    'token_endpoint' => $c['credential']['token_endpoint'], 'token_endpoint_auth' => $c['credential']['client_secret']
                        ? ['type' => 'client_secret_post', 'client_secret' => $c['credential']['client_secret']] : ['type' => 'none']]] : []),
            default => throw new MissionException('mcp_connection_provider_unsupported:' . $c['id'], 422),
        };
    }

    /** A withdrawn workspace connection takes its tokens out of the provider's vaults at once. */
    public function dropWorkspaceCredentials(array $mission): void
    {
        $this->resources->dropCredentials($mission, 'mcp_');
    }

    /** The workspace connections chosen at launch, checked again now: still there, still allowed. */
    private function workspaceConnections(array $mission): array
    {
        if (empty($mission['payload']['configuration']['mcp_connections'])) { return []; }
        if (!$this->workspaceMcp) { throw new MissionException('connection_service_unavailable'); }
        try {
            return $this->workspaceMcp->forSession($mission);
        } catch (AgentMcpException $e) {
            throw new MissionException($e->reason . (isset($e->details['connection_id']) ? ':' . $e->details['connection_id'] : ''), $e->status);
        }
    }
}
