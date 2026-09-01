<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\VisualStudioProjectResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListVisualStudioProjectsRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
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
        $params = (object) $request->getQueryParams();
        $limit = property_exists($params, 'limit') ? max(1, (int) $params->limit) : null;
        $projects = $this->projects
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->filterByStatus(VisualStudioProjectEntity::STATUS_ACTIVE)
            ->sortByUpdated(SortDirection::DESC);

        $res = new ListResource();
        $count = 0;
        foreach ($projects as $project) {
            $metadata = $project->getMetadata() ?? [];

            if (($metadata['document_type'] ?? null) === 'visual_studio_template') {
                continue;
            }

            $res->pushData(new VisualStudioProjectResource($project));
            $count++;

            if ($limit && $count >= $limit) {
                break;
            }
        }

        return new JsonResponse($res);
    }
}
