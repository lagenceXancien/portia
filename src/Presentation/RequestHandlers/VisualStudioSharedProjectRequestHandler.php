<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Resources\Api\VisualStudioSharedProjectResource;
use Presentation\Services\StoredFileUrlRewriter;
use Presentation\Response\JsonResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/visual-studio/shared/[uuid:id]/[*:token]', method: RequestMethod::GET)]
class VisualStudioSharedProjectRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private VisualStudioProjectRepositoryInterface $projects,
        private ?StoredFileUrlRewriter $urls = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $project = $this->projects->ofId(new Id((string) $request->getAttribute('id')));
        } catch (VisualStudioProjectNotFoundException) {
            return $this->notFound();
        }

        if ($project->getStatus() !== VisualStudioProjectEntity::STATUS_ACTIVE) {
            return $this->notFound();
        }

        $metadata = $project->getMetadata() ?? [];
        $share = is_array($metadata['read_only_share'] ?? null)
            ? $metadata['read_only_share']
            : [];
        $token = (string) $request->getAttribute('token');
        $expected = is_string($share['token'] ?? null) ? $share['token'] : '';

        if (($share['enabled'] ?? false) !== true || $expected === '' || !hash_equals($expected, $token)) {
            return $this->notFound();
        }

        $resource = new VisualStudioSharedProjectResource($project, $this->urls);
        $params = $request->getQueryParams();

        if (($params['format'] ?? '') === 'json') {
            return new JsonResponse(
                $resource,
                StatusCode::OK,
                ['Cache-Control' => 'no-store']
            );
        }

        return new ViewResponse(
            '/templates/visual-studio-shared.twig',
            [
                'project' => $resource,
                'snapshot_url' => sprintf(
                    '/visual-studio/shared/%s/%s?format=json',
                    (string) $project->getId(),
                    $token
                ),
            ],
            StatusCode::OK,
            ['Cache-Control' => 'no-store']
        );
    }

    private function notFound(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'Canva partagé introuvable.'],
            StatusCode::NOT_FOUND,
            ['Cache-Control' => 'no-store']
        );
    }
}
