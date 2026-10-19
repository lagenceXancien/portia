<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionWorkFolderMemoryWriter
{
    public function __construct(
        private WorkFolderItemRepositoryInterface $items,
        private WorkspaceCreditRecorder $credits,
    ) {
    }

    public function save(
        WorkFolderItemEntity $item,
        WorkspaceEntity $workspace,
        TranscriptionGenerationResult $generation,
    ): void {
        $this->items->add($item);
        $this->credits->record($workspace, $generation->cost);
        $this->items->flush();
    }
}
