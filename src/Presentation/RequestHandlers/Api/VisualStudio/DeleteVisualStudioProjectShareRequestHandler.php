<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use DateTimeImmutable;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/share', method: RequestMethod::DELETE)]
class DeleteVisualStudioProjectShareRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $project = $this->findProject($this->projects, (string) $request->getAttribute('id'), $workspace, $user);
        $metadata = $project->getMetadata() ?? [];
        $share = is_array($metadata['read_only_share'] ?? null)
            ? $metadata['read_only_share']
            : [];

        if ($share) {
            $share['enabled'] = false;
            $share['revoked_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
            $metadata['read_only_share'] = $share;
            $project->setMetadata($metadata);
            $this->projects->flush();
        }

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}
