<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Listeners;

use Rag\Application\Services\RagDataLifecycleService;
use Workspace\Domain\Events\WorkspaceDeletingEvent;

final readonly class DeleteManagedRagWorkspaceData
{
    public function __construct(private RagDataLifecycleService $lifecycle)
    {
    }

    public function __invoke(WorkspaceDeletingEvent $event): void
    {
        $this->lifecycle->deleteWorkspaceData($event->workspace);
    }
}
