<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Http;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionTools;
use AgentWork\Application\OperationGateway;
use AgentWork\Domain\MissionException;
use AgentWork\Application\MissionGatewayToken;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Stateless Streamable HTTP MCP endpoint. Bearer identity is bound to one mission. */
#[Route('/agent-work/mcp/[uuid:missionId]', RequestMethod::POST)]
final class McpRequestHandler implements RequestHandlerInterface
{
    public function __construct(private MissionStore $store, #[\Easy\Container\Attributes\Inject(MissionGatewayToken::class)] private \AgentWork\Application\MissionGatewayTokenInterface $configuration, private MissionAccess $access,
        private RuntimeProfile $profile, private MissionTools $tools, private OperationGateway $operations) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = null;
        try {
            $mission = $this->store->get((string) $request->getAttribute('missionId'));
            $authorization = $request->getHeaderLine('Authorization');
            if (!empty($mission['payload']['gateway_suspended'])) { throw new MissionException('mission_gateway_suspended', 403); }
            if ($mission['kind'] !== 'mission' || !hash_equals('Bearer ' . $this->configuration->token($mission), $authorization)) { throw new MissionException('invalid_mission_token', 401); }
            $this->profile->admit($mission['workspace_id']);
            $this->access->audience($mission);
            if (($mission['payload']['cancel_requested'] ?? false) || $mission['payload']['context_revoked'] || in_array($mission['status'], ['failed', 'cancelled', 'succeeded', 'reconciliation'], true)) { throw new MissionException('mission_not_executing', 403); }
            $body = $request->getBody()->read(1048577);
            if (strlen($body) > 1048576) { throw new MissionException('request_too_large', 413); }
            $rpc = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($rpc) || array_is_list($rpc) || ($rpc['jsonrpc'] ?? '') !== '2.0') { throw new MissionException('invalid_rpc', 400); }
            $id = $rpc['id'] ?? null;
            if ($id !== null && !is_string($id) && !is_int($id)) { throw new MissionException('invalid_rpc_id', 400); }
            $params = $rpc['params'] ?? [];
            if (($rpc['method'] ?? '') === 'notifications/initialized' && $id === null) { return new JsonResponse(null, 202); }
            $result = match ($rpc['method'] ?? '') {
                'initialize' => ['protocolVersion' => '2025-03-26', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'Avatawork', 'version' => '1.0.0']],
                'ping' => (object) [],
                'tools/list' => ['tools' => $this->definitions($mission)],
                'tools/call' => $this->call($mission, $params),
                default => throw new MissionException('method_not_found', 400),
            };
            return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, ['Cache-Control' => 'no-store']);
        } catch (\Throwable $error) {
            $reason = $error instanceof MissionException ? $error->reason : 'invalid_request';
            return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32000, 'message' => $reason]], $error instanceof MissionException ? $error->httpStatus : 400);
        }
    }
    private function call(array $mission, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) { throw new MissionException('invalid_arguments', 422); }
        // MCP request IDs are transport IDs, not durable operation IDs. Identical
        // writes replay within a mission; intentional repetition needs a fresh operation_key.
        $operationKey = $arguments['operation_key'] ?? MissionStore::fingerprint([$name, $arguments]);
        if (!is_string($operationKey) || $operationKey === '' || strlen($operationKey) > 128) { throw new MissionException('invalid_operation_key', 422); }
        unset($arguments['operation_key']);
        $result = $this->operations->call($mission, $name, $arguments, 'mcp:' . $operationKey);
        return ['content' => [['type' => 'text', 'text' => MissionStore::json($result)]], 'isError' => in_array($result['status'], ['failed', 'rejected', 'reconciliation'], true)];
    }
    private function definitions(array $mission): array
    {
        $definitions = $this->tools->definitions($mission);
        foreach ($definitions as &$definition) {
            $definition['inputSchema']['properties']['operation_key'] = ['type' => 'string', 'maxLength' => 128,
                'description' => 'Stable key for this operation. Reuse on retry; choose a new key only for an intentional new operation or refreshed read.'];
        }
        return $definitions;
    }
}
