<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Http;

use AgentWork\Application\CrmTrial;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The trial CRM as an MCP server (Streamable HTTP, stateless), for the pilot « Nouveau prospect » (14/11).
 * A workspace connects it under Workspace › MCP connections with its address and key, like a real CRM;
 * the key is bound to that workspace and the platform's secret.
 */
#[Route('/crm-trial/mcp/[uuid:workspaceId]', RequestMethod::POST)]
final class CrmTrialMcpRequestHandler implements RequestHandlerInterface
{
    public function __construct(private CrmTrial $crm)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspaceId = (string) $request->getAttribute('workspaceId');
        try {
            $expected = 'Bearer ' . CrmTrial::token($workspaceId);
        } catch (\RuntimeException) {
            return self::failure(null, 'The trial CRM is not set up on this server.', 503);
        }
        if (!hash_equals($expected, $request->getHeaderLine('Authorization'))) {
            return self::failure(null, 'Invalid key.', 401);
        }
        $body = $request->getBody()->read(262145);
        $rpc = json_decode($body, true);
        if (strlen($body) > 262144 || !is_array($rpc) || ($rpc['jsonrpc'] ?? '') !== '2.0') {
            return self::failure(null, 'Invalid request.', 400);
        }
        $id = $rpc['id'] ?? null;
        if ($id === null) {
            return new JsonResponse(null, 202); // a notification
        }
        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
        $result = match ($rpc['method'] ?? '') {
            'initialize' => [
                'protocolVersion' => '2025-03-26', 'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'CRM d’essai', 'version' => '1.0.0'],
                'instructions' => 'The agency\'s CRM: companies, their contacts, their deal and its dated milestones. Search before creating; never create a duplicate.',
            ],
            'ping' => (object) [],
            'tools/list' => ['tools' => CrmTrial::tools()],
            'tools/call' => $this->call($workspaceId, $params),
            default => null,
        };
        if ($result === null) {
            return self::failure($id, 'Method not found.', 200, -32601);
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, ['Cache-Control' => 'no-store']);
    }

    /** @return array<string,mixed> */
    private function call(string $workspaceId, array $params): array
    {
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            $answer = $this->crm->call($workspaceId, (string) ($params['name'] ?? ''), $arguments);
            $error = false;
        } catch (InvalidArgumentException $refused) {
            // A refusal is the tool's answer: the Agent reads it and corrects itself.
            $answer = ['error' => $refused->getMessage()];
            $error = true;
        }

        return ['content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]], 'isError' => $error];
    }

    private static function failure(mixed $id, string $message, int $status, int $code = -32000): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
