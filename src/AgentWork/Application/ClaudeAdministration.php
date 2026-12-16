<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, PluginImport};
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
final class ClaudeAdministration
{
    public function __construct(private ManagedAgentsClient $client, private MissionStore $store) {}
    public function operate(UserEntity $user, array $input, string $key): array
    {
        if (!$user->canAdmin(AdminPermission::AGENTS_MANAGE)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        $action = $input['action'] ?? 'inspect';
        if ($action === 'plugin_diagnostic') { return PluginImport::inspect($input['definition'] ?? []); }
        if ($action === 'inspect') {
            $result = [];
            foreach (['agents', 'models', 'skills', 'environments', 'deployments', 'dreams', 'memory_stores'] as $resource) {
                try {
                    $page = $this->client->request('GET', '/' . $resource, query: ['limit' => 20]);
                    $result[$resource] = ['status' => 'accessible', 'note' => 'Lecture vérifiée ; une recette d’exécution reste nécessaire.',
                        'data' => array_map(fn ($r) => array_intersect_key($r, array_flip(['id', 'name', 'display_name', 'version', 'latest_version_id', 'status', 'paused', 'schedule'])), $page['data'] ?? [])];
                } catch (\Throwable $e) { $result[$resource] = ['status' => 'unavailable', 'reason' => $e instanceof MissionException ? $e->reason : 'provider_unavailable']; }
            }
            $result['native_scheduling'] = ['status' => 'blocked', 'reason' => 'native_deployment_bypasses_credit_reservation', 'alternative' => 'Temporal'];
            return $result;
        }
        if (in_array($action, ['deployment_run', 'deployment_unpause', 'deployment_create'], true)) { throw new MissionException('native_deployment_bypasses_credit_reservation', 409); }
        if (in_array($action, ['deployment_pause', 'deployment_archive'], true)) {
            $remote = ManagedAgentsClient::id($input['id']);
            $op = $action === 'deployment_pause' ? 'pause' : 'archive';
            return $this->client->request('POST', '/deployments/' . $remote . '/' . $op);
        }
        throw new MissionException('unsupported_claude_administration_action', 422);
    }
}
