<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;

final class TranscriptionWorkFolderMemoryItemFactory
{
    public function create(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        UserEntity $user,
        TranscriptionGenerationResult $generation,
        ?string $title = null,
    ): WorkFolderItemEntity {
        $item = new WorkFolderItemEntity(
            $folder,
            WorkFolderItemType::NOTE,
            $this->itemTitle($transcription, $title),
            $user
        );

        $item
            ->setBody($generation->text)
            ->setMetadata([
                'source_type' => 'transcription',
                'source_transcription_id' => (string) $transcription->getId(),
                'source_title' => (string) ($transcription->getTitle()->value ?? ''),
                'tool' => 'transcriber',
                'action' => 'summary',
                'summary_kind' => 'folder_memory',
                'generated_by_ai' => true,
                'work_folder_id' => (string) $folder->getId(),
            ]);

        return $item;
    }

    private function itemTitle(TranscriptionEntity $transcription, ?string $title): string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            return $title;
        }

        return sprintf(
            'Synthese - %s',
            trim((string) ($transcription->getTitle()->value ?? 'Transcription'))
        );
    }
}
