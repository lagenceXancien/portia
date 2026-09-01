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

#[Route(path: '/[uuid:id]/share', method: RequestMethod::POST)]
class CreateVisualStudioProjectShareRequestHandler extends VisualStudioProjectsApi implements RequestHandlerInterface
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

        if (!isset($share['token']) || !is_string($share['token']) || $share['token'] === '') {
            $share['token'] = bin2hex(random_bytes(24));
        }

        $share['enabled'] = true;
        $share['created_at'] ??= (new DateTimeImmutable())->format(DATE_ATOM);
        $share['updated_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $metadata['read_only_share'] = $share;

        $project->setMetadata($metadata);
        $this->projects->flush();

        return new JsonResponse(new VisualStudioProjectResource($project));
    }
}
