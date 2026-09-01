<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\VisualStudioTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/templates/[uuid:id]', method: RequestMethod::PATCH)]
class UpdateVisualStudioTemplateRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private VisualStudioProjectRepositoryInterface $projects
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'system' => 'sometimes',
            'visibility' => 'sometimes|nullable|string|in:private,published',
        ]);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) ($request->getParsedBody() ?: []);
        $project = $this->findProject($this->projects, (string) $request->getAttribute('id'), $workspace, $user);
        $metadata = $project->getMetadata() ?? [];

        if (($metadata['document_type'] ?? null) !== 'visual_studio_template') {
            throw new NotFoundException();
        }

        if (property_exists($payload, 'system')) {
            if ($user->getRole() !== Role::ADMIN) {
                throw new HttpException(
                    message: 'Seuls les administrateurs peuvent publier des modèles Canva système.',
                    statusCode: StatusCode::FORBIDDEN
                );
            }

            $isSystem = filter_var($payload->system, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($isSystem === null) {
                throw new HttpException(
                    message: 'System must be a boolean value.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    param: 'system'
                );
            }

            $metadata['template_system'] = $isSystem;

            if ($isSystem) {
                $metadata['template_visibility'] = 'published';
                $metadata['template_published_at'] = trim((string) ($metadata['template_published_at'] ?? '')) ?: date(DATE_ATOM);
            }
        }

        if (!property_exists($payload, 'visibility')) {
            $project->setMetadata($metadata);
            $this->projects->flush();

            return new JsonResponse(new VisualStudioTemplateResource($project, $user));
        }

        $visibility = (string) ($payload->visibility ?: 'private');
        $publishedAt = trim((string) ($metadata['template_published_at'] ?? ''));
        $metadata['template_visibility'] = $visibility;
        $metadata['template_published_at'] = $visibility === 'published'
            ? ($publishedAt ?: date(DATE_ATOM))
            : '';
        $metadata['template_system'] = $visibility === 'published'
            ? (bool) ($metadata['template_system'] ?? false)
            : false;

        $project->setMetadata($metadata);
        $this->projects->flush();

        return new JsonResponse(new VisualStudioTemplateResource($project, $user));
    }
}
