<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateVisualStudioProjectRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioProjectRepositoryInterface $projects,
        private WorkFolderRepositoryInterface $folders
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|nullable|string|max:255',
            'flow' => 'sometimes|array',
            'metadata' => 'sometimes|nullable|array',
            'schema_version' => 'sometimes|integer',
            'status' => 'sometimes|string|in:active,archived',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) ($request->getParsedBody() ?: []);
        $project = $this->findProject($this->projects, (string) $request->getAttribute('id'), $workspace, $user);

        if (property_exists($payload, 'title')) {
            $project->setTitle((string) ($payload->title ?: 'Untitled flow'));
        }

        if (property_exists($payload, 'flow')) {
            $project->setFlow($this->normalizeArray($payload->flow));
        }

        if (property_exists($payload, 'metadata')) {
            $project->setMetadata($this->normalizeProjectMetadata(
                $payload->metadata,
                $this->folders,
                $workspace,
                $user
            ));
        }

        if (property_exists($payload, 'schema_version')) {
            $project->setSchemaVersion((int) $payload->schema_version);
        }

        if (property_exists($payload, 'status')) {
            $project->setStatus((string) $payload->status);
        }

        $this->projects->flush();

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}
