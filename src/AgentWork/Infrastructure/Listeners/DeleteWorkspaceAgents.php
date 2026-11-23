<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Listeners;

use AgentWork\Application\AgentDefinitions;
use Workspace\Domain\Events\WorkspaceDeletingEvent;

/** A workspace is removed (11/11): the Agents its owner made go with it, and their routines. */
final readonly class DeleteWorkspaceAgents
{
    public function __construct(private AgentDefinitions $agents)
    {
    }

    public function __invoke(WorkspaceDeletingEvent $event): void
    {
        $this->agents->deleteAllOf((string) $event->workspace->getId());
    }
}
