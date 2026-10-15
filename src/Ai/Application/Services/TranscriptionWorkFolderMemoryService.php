<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionWorkFolderMemoryService
{
    public function __construct(
        private TranscriptionWorkFolderAccessService $access,
        private TranscriptionAiGenerator $generator,
        private TranscriptionFolderMemoryPrompt $prompts,
        private TranscriptionWorkFolderMemoryItemFactory $items,
        private TranscriptionWorkFolderMemoryWriter $writer,
    ) {
    }

    public function createMemoryItem(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?string $title = null,
    ): WorkFolderItemEntity {
        $this->access->assertCanCreate($transcription, $folder, $workspace, $user);
        $generation = $this->generator->generate(
            $workspace,
            $this->prompts->build($transcription, $folder, $user),
            0.2,
            'The AI provider returned an empty transcription folder memory.',
        );
        $item = $this->items->create(
            $transcription,
            $folder,
            $user,
            $generation,
            $title,
        );
        $this->writer->save($item, $workspace, $generation);

        return $item;
    }
}
