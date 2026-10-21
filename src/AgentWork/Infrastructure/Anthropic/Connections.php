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
        $unattended = ($mission['payload']['configuration']['unattended'] ?? false) === true;
        foreach ($this->workspaceConnections($mission) as $i => $c) {
            $configs = self::toolConfigs($c['policies'], $c['read_only'], $mode, $unattended);
            // A server whose every tool is blocked is not offered at all.
            if (!array_filter($configs, fn ($config) => $config['enabled'])) { continue; }
            $name = 'mcp_' . $i;
            if ($c['credential']['type'] !== 'none') {
                $vault = $this->resources->ensure($mission, 'vault', '/vaults', [], $name, 'display_name');
                $this->resources->ensure($mission, 'credential', '/vaults/' . $vault['id'] . '/credentials', ['auth' => self::credential($c)], $name, 'display_name');
                $result['vaults'][] = $vault['id'];
            }
            $result['servers'][] = ['type' => 'url', 'name' => $name, 'url' => $c['url']];
            $result['tools'][] = ['type' => 'mcp_toolset', 'mcp_server_name' => $name, 'default_config' => ['enabled' => false], 'configs' => $configs];
            $result['labels'][$name] = $c['name'];
        }
        return $result;
    }

    /**
     * A tool's policy set by the workspace, crossed with the mission's mode.
     * Blocked (or awaiting review) never runs, not even in bypass; plan keeps
     * read-only tools only; « ask » waits for a person unless the person chose
     * to let everything through. Without a witness (a routine), « ask » is
     * left out: nobody would answer, and bypass is not anyone's choice there.
     *
     * @param array<string,string> $policies name => allow|ask|block
     * @param list<string> $readOnly
     * @return list<array{name:string,enabled:bool,permission_policy?:array{type:string}}>
     */
    public static function toolConfigs(array $policies, array $readOnly, string $mode, bool $unattended = false): array
    {
        $configs = [];
        foreach ($policies as $tool => $policy) {
            $enabled = $policy !== 'block' && !($unattended && $policy === 'ask')
                && ($mode !== AuthorizationMode::PLAN || in_array($tool, $readOnly, true));
            $type = $policy === 'allow' || AuthorizationMode::letsAskedToolsRun($mode, $unattended) ? 'always_allow' : 'always_ask';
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
