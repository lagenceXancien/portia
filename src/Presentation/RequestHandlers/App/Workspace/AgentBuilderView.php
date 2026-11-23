<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The page where the owner of a shared workspace makes or changes one of its Agents (14/11, after Claude Console):
 * « What do you want to build? », then the sheet in sections. It replaced the form folded in the « Agents » tab.
 */
#[Route(path: '/agents/new', method: RequestMethod::GET)]
#[Route(path: '/agents/[uuid:agentId]', method: RequestMethod::GET)]
final class AgentBuilderView extends WorkspaceView implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $access,
        private \Presentation\Services\ChatModelDirectory $models,
        private \Presentation\Services\ChatFeatureGate $chat,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $this->access->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, $workspace);
        if ($workspace->isPersonal()) {
            return new RedirectResponse('/app/workspace#agents');
        }
        $id = $request->getAttribute('agentId');

        return new ViewResponse('/templates/app/workspace/agent-builder.twig', [
            'agent_id' => is_string($id) ? $id : null,
            // « Describe your Agent » is the chat's own bar (14/11): it needs the chat's model catalogue.
            'chat_services' => $this->chat->isEnabledFor($workspace) ? $this->models->services($workspace) : [],
        ]);
    }
}
