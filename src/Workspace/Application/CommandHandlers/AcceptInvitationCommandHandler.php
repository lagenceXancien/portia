<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Workspace\Application\Commands\AcceptInvitationCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Exceptions\InvitationNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class AcceptInvitationCommandHandler
{
    public function __construct(
        private WorkspaceRepositoryInterface $repo,
        private ?\Psr\EventDispatcher\EventDispatcherInterface $dispatcher = null,
    ) {
    }

    /**
     * @throws WorkspaceNotFoundException
     * @throws InvitationNotFoundException
     * @throws \Workspace\Domain\Exceptions\InvitationEmailMismatchException
     */
    public function handle(AcceptInvitationCommand $cmd): WorkspaceEntity
    {
        $ws = $this->repo->ofId($cmd->workspaceId);
        // What it promised (« Projets », 18/11), read before accepting removes it.
        $access = $ws->getInvitationById($cmd->id)->getAccess();
        $ws->acceptInvitation($cmd->id, $cmd->user);

        $cmd->user->setCurrentWorkspace($ws);
        if ($access !== []) {
            $this->dispatcher?->dispatch(new \Workspace\Domain\Events\InvitationAcceptedEvent($ws, $cmd->user, $access));
        }

        return $ws;
    }
}
