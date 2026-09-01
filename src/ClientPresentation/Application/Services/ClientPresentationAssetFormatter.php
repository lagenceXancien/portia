<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Entities\CodeDocumentEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Presentation\Resources\Api\FileResource;
use Presentation\Resources\Api\ImageFileResource;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;

/**
 * Maps the supported library variants to one stable Presenter asset contract.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
final class ClientPresentationAssetFormatter
{
    public function taskAsset(WorkFolderTaskEntity $task, ?UserEntity $viewer): array
    {
        $document = $task->getDocument();
        $documentIsReadable = $viewer !== null
            && !$document->hasMeta('coach_runtime')
            && (new LibraryItemReadPolicy())->isGranted(
                $viewer,
                $document,
                $task->getFolder()->getWorkspace(),
            );
        $documentText = $documentIsReadable
            ? trim((string) $document->getContent()->value)
            : '';
        $text = $documentText !== ''
            ? $documentText
            : trim((string) $task->getDescription());

        return [
            'id' => 'task:' . (string) $task->getId(),
            'type' => 'task',
            'title' => $task->getTitle(),
            'description' => trim((string) $task->getDescription()),
            'thumbnail_url' => null,
            'preview_url' => $documentIsReadable ? '/app/editor/' . (string) $document->getId() : null,
            'source' => 'work_folder_task',
            'presentation_mode' => 'native_text',
            'metadata' => [
                'task_id' => (string) $task->getId(),
                'status' => $task->getStatus()->value,
                'priority' => $task->getPriority()->value,
                'document_id' => $documentIsReadable ? (string) $document->getId() : null,
                'document_title' => $documentIsReadable ? $document->getTitle()->value : null,
                'text' => $text,
            ],
        ];
    }

    public function libraryItemAsset(array $asset, AbstractLibraryItemEntity $item): array
    {
        $asset['source'] = 'library_item';
        $asset['metadata']['model'] = (string) $item->getModel()->value;

        $mediaAsset = $this->mediaAsset($asset, $item);
        if ($mediaAsset !== null) {
            return $mediaAsset;
        }

        return $this->textAsset($asset, $item) ?? $asset;
    }

    private function mediaAsset(array $asset, AbstractLibraryItemEntity $item): ?array
    {
        if ($item instanceof ImageEntity && $item->getOutputFile()) {
            return $this->imageAsset($asset, $item);
        }

        if ($item instanceof VideoEntity && $item->getOutputFile()) {
            return $this->videoAsset($asset, $item);
        }

        if ($item instanceof CompositionEntity) {
            return $this->compositionAsset($asset, $item);
        }

        if ($item instanceof SpeechEntity) {
            return $this->speechAsset($asset, $item);
        }

        if ($item instanceof IsolatedVoiceEntity) {
            return $this->isolatedVoiceAsset($asset, $item);
        }

        return null;
    }

    private function imageAsset(array $asset, ImageEntity $item): array
    {
        $outputFile = $item->getOutputFile();
        $file = (new ImageFileResource($outputFile))->jsonSerialize();
        $asset['type'] = 'image';
        $asset['presentation_mode'] = 'media';
        $asset['file_id'] = (string) $outputFile->getId();
        $asset['thumbnail_url'] = $file['url'] ?? null;
        $asset['preview_url'] = $file['url'] ?? $asset['preview_url'];
        $asset['metadata']['width'] = $file['width'] ?? null;
        $asset['metadata']['height'] = $file['height'] ?? null;
        $asset['metadata']['file_id'] = (string) $outputFile->getId();

        return $asset;
    }

    private function videoAsset(array $asset, VideoEntity $item): array
    {
        $outputFile = $item->getOutputFile();
        $coverImage = $item->getCoverImage();
        $file = (new FileResource($outputFile))->jsonSerialize();
        $cover = $coverImage ? (new ImageFileResource($coverImage))->jsonSerialize() : null;
        $asset['type'] = 'video';
        $asset['presentation_mode'] = 'media';
        $asset['file_id'] = (string) $outputFile->getId();
        $asset['cover_file_id'] = $coverImage ? (string) $coverImage->getId() : null;
        $asset['thumbnail_url'] = $cover['url'] ?? null;
        $asset['preview_url'] = $file['url'] ?? $asset['preview_url'];
        $asset['metadata']['file_id'] = $asset['file_id'];
        $asset['metadata']['cover_file_id'] = $asset['cover_file_id'];

        return $asset;
    }

    private function compositionAsset(array $asset, CompositionEntity $item): array
    {
        $outputFile = $item->getOutputFile();
        $coverImage = $item->getCoverImage();
        $file = (new FileResource($outputFile))->jsonSerialize();
        $cover = $coverImage ? (new ImageFileResource($coverImage))->jsonSerialize() : null;
        $asset['type'] = 'audio';
        $asset['presentation_mode'] = 'media';
        $asset['description'] = trim((string) ($item->getLyrics() ?: $asset['description']));
        $asset['file_id'] = (string) $outputFile->getId();
        $asset['cover_file_id'] = $coverImage ? (string) $coverImage->getId() : null;
        $asset['thumbnail_url'] = $cover['url'] ?? null;
        $asset['preview_url'] = $file['url'] ?? $asset['preview_url'];
        $asset['metadata']['file_id'] = $asset['file_id'];
        $asset['metadata']['cover_file_id'] = $asset['cover_file_id'];
        $asset['metadata']['tags'] = $item->getTags();

        return $asset;
    }

    private function speechAsset(array $asset, SpeechEntity $item): array
    {
        $outputFile = $item->getOutputFile();
        $file = (new FileResource($outputFile))->jsonSerialize();
        $asset['type'] = 'audio';
        $asset['presentation_mode'] = 'media';
        $asset['description'] = trim((string) $item->getContent()->value);
        $asset['file_id'] = (string) $outputFile->getId();
        $asset['preview_url'] = $file['url'] ?? $asset['preview_url'];
        $asset['metadata']['file_id'] = $asset['file_id'];
        $asset['metadata']['resource_type'] = 'speech';

        return $asset;
    }

    private function isolatedVoiceAsset(array $asset, IsolatedVoiceEntity $item): array
    {
        $outputFile = $item->getOutputFile();
        $file = (new FileResource(
            $outputFile,
            '/api/library/isolated-voices/' . (string) $item->getId()
                . '/files/' . (string) $outputFile->getId() . '/content',
        ))->jsonSerialize();
        $asset['type'] = 'audio';
        $asset['presentation_mode'] = 'media';
        $asset['file_id'] = (string) $outputFile->getId();
        $asset['preview_url'] = $file['url'] ?? $asset['preview_url'];
        $asset['metadata']['file_id'] = $asset['file_id'];
        $asset['metadata']['resource_type'] = 'isolated_voice';

        return $asset;
    }

    private function textAsset(array $asset, AbstractLibraryItemEntity $item): ?array
    {
        if ($item instanceof DocumentEntity) {
            return $this->makeTextAsset($asset, 'document', (string) $item->getContent()->value);
        }

        if ($item instanceof ConversationEntity) {
            return $this->makeTextAsset($asset, 'conversation', $this->conversationText($item));
        }

        if ($item instanceof TranscriptionEntity) {
            return $this->makeTextAsset($asset, 'transcription', $item->getContent()->text);
        }

        if ($item instanceof CodeDocumentEntity) {
            return $this->makeTextAsset($asset, 'code_document', (string) $item->getContent()->value);
        }

        if ($item instanceof MemoryEntity) {
            return $this->makeTextAsset($asset, 'memory', (string) $item->getContent()->value);
        }

        if ($item instanceof ClassificationEntity) {
            $content = json_encode(
                $item->getContent(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            return $this->makeTextAsset($asset, 'classification', $content ?: '');
        }

        return null;
    }

    private function makeTextAsset(array $asset, string $type, string $text): array
    {
        $text = trim($text);
        $asset['type'] = $type;
        $asset['presentation_mode'] = 'native_text';
        $asset['metadata']['text'] = $text;
        $asset['metadata']['excerpt'] = mb_substr(strip_tags($text), 0, 320);

        return $asset;
    }

    private function conversationText(ConversationEntity $conversation): string
    {
        $parts = [];
        foreach ($conversation->getMessages() as $message) {
            $text = trim((string) $message->getText());
            if ($text === '') {
                continue;
            }

            $label = $message->getRole()->value === 'assistant'
                ? 'Assistant'
                : 'Utilisateur';
            $parts[] = '### ' . $label . "\n\n" . $text;
        }

        return trim(implode("\n\n", $parts));
    }
}
