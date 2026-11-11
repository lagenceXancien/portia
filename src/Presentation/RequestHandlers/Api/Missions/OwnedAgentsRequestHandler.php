<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\AgentDefinitions;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Agents the owner of a shared workspace makes for it (11/11, lot 3): made from a starting model,
 * within the number the plan allows. Who may, and what comes from the model, is decided by
 * AgentDefinitions; this door only answers what the owner's screen shows.
 */
#[Route('/missions/owned-agents', RequestMethod::GET)]
#[Route('/missions/owned-agents', RequestMethod::POST)]
#[Route('/missions/owned-agents/[uuid:agentId]', RequestMethod::POST)]
#[Route('/missions/owned-agents/[uuid:agentId]/delete', RequestMethod::POST)]
final class OwnedAgentsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentDefinitions $agents)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
                throw new MissionException('authentication_required', 401);
            }
            $agentId = $request->getAttribute('agentId');
            $agentId = is_string($agentId) && $agentId !== '' ? $agentId : null;
            if ($request->getMethod() === 'POST') {
                if (str_ends_with($request->getUri()->getPath(), '/delete')) {
                    $this->agents->deleteForWorkspace($user, $workspace, (string) $agentId, false);
                } else {
                    $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
                    $key = $request->getHeaderLine('Idempotency-Key');
                    $this->agents->saveForWorkspace($user, $workspace, $input, $key !== '' ? $key : bin2hex(random_bytes(16)), $agentId);
                }
            }

            return new JsonResponse($this->screen($user, $workspace), headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $error) {
            $status = match ($error->httpStatus) {
                401 => StatusCode::UNAUTHORIZED,
                403 => StatusCode::FORBIDDEN,
                404 => StatusCode::NOT_FOUND,
                409 => StatusCode::CONFLICT,
                default => StatusCode::UNPROCESSABLE_ENTITY,
            };

            return new JsonResponse(['code' => $error->reason], $status);
        }
    }

    /** What the owner's screen shows: nothing of an engine, a resource or the model's own instructions. */
    private function screen(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $models = array_map(static fn (array $model): array => [
            'id' => $model['id'], 'name' => $model['name'], 'description' => $model['description'] ?: $model['usage'],
            'automation' => $model['automation'],
        ], $this->agents->startingModels());
        $names = array_column($models, 'name', 'id');
        $agents = array_map(static fn (array $agent): array => [
            'id' => (string) $agent['id'],
            'revision' => (int) $agent['revision'],
            'name' => (string) $agent['name'],
            'role' => (string) ($agent['role'] ?? ''),
            'usage' => (string) ($agent['usage'] ?? ''),
            'instructions' => (string) ($agent['own_instructions'] ?? ''),
            'automation' => ($agent['automation']['enabled'] ?? false) === true,
            'max_credits' => $agent['automation']['max_credits'] ?? null,
            'status' => (int) $agent['status'] === 1,
            'template_id' => (string) ($agent['template_id'] ?? ''),
            'template_name' => (string) ($names[$agent['template_id'] ?? ''] ?? ''),
        ], $this->agents->ownedBy($user, $workspace));

        return ['agents' => $agents, 'models' => $models, 'cap' => AgentDefinitions::cap($workspace)];
    }
}
