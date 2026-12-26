<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use AgentWork\Application\AgentDefinitions;
use AgentWork\Infrastructure\RuntimeProfile;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * An Agent as a member of the team (lot 6, 25/12): what it does, the works the reader may open, its Routines and what
 * it remembers. Its settings stay on the page of the workspace's owner.
 */
#[Route(path: '/agents/[uuid:agentId]', method: RequestMethod::GET)]
final class AgentView extends AppView implements RequestHandlerInterface
{
    public function __construct(private AgentDefinitions $agents, private RuntimeProfile $engine)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $id = $request->getAttribute('agentId');
        $open = $this->engine->enabled((string) $workspace->getId())
            ? array_column($this->agents->availableFor($workspace, $user), null, 'id') : [];
        if (!isset($open[$id])) {
            return new RedirectResponse('/app');
        }
        // Only a shared workspace has Agents of its own, which its owner sets up: asked elsewhere, the question itself
        // is refused and the page did not open (real trial of 25/12).
        $isOwner = $workspace->isShared() && $workspace->getOwner()->getId()->equals($user->getId());
        $isMade = $isOwner && in_array($id, array_column($this->agents->ownedBy($user, $workspace), 'id'), true);

        return new ViewResponse('/templates/app/agent.twig', [
            'agent' => array_intersect_key($open[$id], array_flip(['id', 'name', 'usage', 'description'])),
            'can_edit' => $isMade,
        ]);
    }
}
