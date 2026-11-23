<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Application\Commands\CreateWorkspaceCommand;
use Workspace\Application\SharedWorkspaceAllowance;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Events\WorkspaceCreatedEvent;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceKind;

class CreateWorkspaceCommandHandler
{
    public function __construct(
        private WorkspaceRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,

        #[Inject('option.site.workspace_cap')]
        private null|string|int $workspaceCap = null,
    ) {}

    public function handle(CreateWorkspaceCommand $cmd): WorkspaceEntity
    {
        $user = $cmd->user;

        // 12/11: the plan of the person's personal workspace says how many shared ones they create.
        if (SharedWorkspaceAllowance::left($user, $this->workspaceCap) === 0) {
            throw new OwnedWorkspaceCapException();
        }

        $workspace = $user->createWorkspace($cmd->name, WorkspaceKind::SHARED);

        if ($cmd->address) {
            $workspace->setAddress($cmd->address);
        }

        // Add the workspace to the repository
        $this->repo->add($workspace);

        // Dispatch the workspace created event
        $event = new WorkspaceCreatedEvent($workspace);
        $this->dispatcher->dispatch($event);

        return $workspace;
    }
}
