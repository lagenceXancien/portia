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
#[Route('/missions/owned-agents/sketch', RequestMethod::POST)]
#[Route('/missions/owned-agents/[uuid:agentId]', RequestMethod::POST)]
#[Route('/missions/owned-agents/[uuid:agentId]/delete', RequestMethod::POST)]
final class OwnedAgentsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentDefinitions $agents, private ?\AgentWork\Application\AgentConnectors $connectors = null,
        private ?\AgentWork\Application\AgentSketch $sketch = null,
        private ?\Ai\Infrastructure\Services\DocumentReader\DocumentReader $reader = null)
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
            // Making an Agent by talking (14/11): one turn — the talk, the sheet on the page, the joined documents.
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/sketch')) {
                if ($this->sketch === null) { throw new MissionException('agent_sketch_unavailable', 503); }
                $this->agents->ownedBy($user, $workspace); // Only the owner of a shared workspace asks.
                // The body parser hands an object, form fields included (RequestBodyParserMiddleware).
                $body = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
                // Sent as a form when documents are joined: the turn travels as « payload ».
                $input = is_string($body['payload'] ?? null) ? (json_decode($body['payload'], true) ?: []) : $body;
                $messages = is_array($input['messages'] ?? null) ? $input['messages']
                    : [['role' => 'user', 'text' => (string) ($input['description'] ?? '')]];

                return new JsonResponse($this->sketch->converse($workspace, $messages, is_array($input['sheet'] ?? null) ? $input['sheet'] : null,
                    $this->agents->scratchModels($workspace), $this->connectors?->offered($workspace, $user) ?? [],
                    is_string($input['model'] ?? null) ? $input['model'] : null, $this->attachments($request)), headers: ['Cache-Control' => 'private, no-store']);
            }
            if ($request->getMethod() === 'POST') {
                if (str_ends_with($request->getUri()->getPath(), '/delete')) {
                    $this->agents->deleteForWorkspace($user, $workspace, (string) $agentId, false);
                } else {
                    $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
                    $key = $request->getHeaderLine('Idempotency-Key');
                    $this->agents->saveForWorkspace($user, $workspace, $input, $key !== '' ? $key : bin2hex(random_bytes(16)), $agentId);
                }
            }

            // The actions of one connector, for the sheet to tick (14/11, step 2): only one the plan opens.
            $toolkit = strtolower(trim((string) ($request->getQueryParams()['toolkit'] ?? '')));
            if ($request->getMethod() === 'GET' && $toolkit !== '') {
                $open = array_column($this->connectors?->offered($workspace, $user) ?? [], 'toolkit');
                $this->agents->ownedBy($user, $workspace); // Only the owner of a shared workspace asks.

                return new JsonResponse(['data' => in_array($toolkit, $open, true) ? $this->connectors->actionsOf($toolkit) : []], headers: ['Cache-Control' => 'private, no-store']);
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

    /**
     * The documents joined in the chat's bar, read as text (Word, PDF, text…): three at most, 10 MB each.
     *
     * @return list<array{name:string,text:string}>
     */
    private function attachments(ServerRequestInterface $request): array
    {
        $files = $request->getUploadedFiles()['files'] ?? [];
        $read = [];
        foreach (array_slice(is_array($files) ? $files : [$files], 0, 3) as $file) {
            if (!$file instanceof \Psr\Http\Message\UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK || ($file->getSize() ?? 0) > 10 * 1024 * 1024) {
                continue;
            }
            $name = basename((string) $file->getClientFilename());
            $text = $this->reader?->read((string) $file->getStream(), strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: null, 20000);
            if (is_string($text) && trim($text) !== '') {
                $read[] = ['name' => $name, 'text' => $text];
            }
        }

        return $read;
    }

    /** What the owner's screen shows: nothing of an engine, a resource or the model's own instructions. */
    private function screen(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $models = array_map(fn (array $model): array => [
            'id' => $model['id'], 'name' => $model['name'], 'description' => $model['description'] ?: $model['usage'],
            'automation' => $model['automation'],
            // Copied into the owner's sheet when picked (14/11, step 3).
            'sheet' => $this->agents->copyOf($model['id']),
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
            'copied_from' => (string) ($names[$agent['copied_from'] ?? ''] ?? ''),
            // Made from scratch, everything is the owner's (14/11, step 2), the engine aside.
            'model' => (string) ($agent['model'] ?? ''),
            'tools' => $agent['tools'] ?? null,
            'gestures' => $agent['gestures'] ?? [],
            'gestures_ask' => $agent['gestures_ask'] ?? [],
            'connectors' => $agent['connectors'] ?? [],
            'connector_actions' => (object) ($agent['connector_actions'] ?? []),
            'portia_access' => $agent['portia_access'] ?? null,
            'mcp' => ($agent['mcp']['accepts'] ?? false) === true,
            'run_budget' => $agent['run_budget'] ?? null,
        ], $this->agents->ownedBy($user, $workspace));

        return ['agents' => $agents, 'models' => $models, 'cap' => AgentDefinitions::cap($workspace),
            // What an Agent made from scratch may be built on: the plan's models and the person's connectors.
            'scratch' => ['models' => $this->agents->scratchModels($workspace), 'connectors' => $this->connectors?->offered($workspace, $user) ?? []]];
    }
}
