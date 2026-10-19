<?php
declare(strict_types=1);
namespace AgentWork\Application;

use AgentWork\Domain\MissionException;

final class MissionGatewayToken implements MissionGatewayTokenInterface
{
    public function token(array $mission): string
    {
        $secret = (string) env('AGENT_WORK_MCP_SECRET', '');
        if (strlen($secret) < 32) { throw new MissionException('mcp_secret_required', 503); }
        $scope = $mission['id'] . ':' . $mission['workspace_id'] . ':' . $mission['created_at'];
        if (($mission['payload']['attempt_number'] ?? 1) > 1) { $scope .= ':' . $mission['payload']['attempt_id']; }
        if (!empty($mission['payload']['gateway_epoch'])) { $scope .= ':' . $mission['payload']['gateway_epoch']; }
        return hash_hmac('sha256', $scope, $secret);
    }
}
