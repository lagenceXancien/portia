<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Governance\AxBrainOverview;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * GET /api/workspaces/{id}/microsoft/ax-brain: what the AX Brain settings
 * page shows its owner (AX Brain and SharePoint, lot 1).
 */
#[Route(path: '/ax-brain', method: RequestMethod::GET)]
final class ReadAxBrainOverviewRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private AxBrainOverview $overview,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $owner */
        $owner = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $owner,
            (string) $request->getAttribute('workspace_id'),
        );

        return new JsonResponse($this->overview->describe($workspace), headers: ['Cache-Control' => 'no-store']);
    }
}
