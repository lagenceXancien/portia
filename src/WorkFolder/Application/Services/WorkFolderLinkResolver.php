<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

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
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderLinkResolver
{
    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private DataUnitRepositoryInterface $dataUnits,
        private AssistantRepositoryInterface $assistants,
        private ?LibraryItemReadPolicy $libraryReadPolicy = null,
    ) {
    }

    /**
     * @return array{
     *   is_available: bool,
     *   href: ?string,
     *   title: ?string,
     *   object: ?string,
     *   description: ?string,
     *   unavailable_reason: ?string
     * }
     */
    public function resolve(
        WorkFolderLinkEntity $link,
        ?UserEntity $user = null,
    ): array {
        return match ($link->getType()) {
            WorkFolderLinkType::CONVERSATION => $this->resolveConversation($link, $user),
            WorkFolderLinkType::ASSISTANT => $this->resolveAssistant($link),
            WorkFolderLinkType::SOURCE => $this->resolveDataUnit($link, LinkUnitEntity::class),
            WorkFolderLinkType::FILE => $this->resolveDataUnit($link, FileUnitEntity::class),
            WorkFolderLinkType::LIBRARY_ITEM => $this->resolveLibraryItem($link, $user),
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function resolveConversation(
        WorkFolderLinkEntity $link,
        ?UserEntity $user,
    ): array {
        try {
            $item = $this->libraryItems->ofId($link->getResourceId());
        } catch (LibraryItemNotFoundException) {
            return $this->unavailable('unavailable');
        }

        if (
            !($item instanceof ConversationEntity)
            || !$this->canResolveLibraryItem($link, $item, $user)
        ) {
            return $this->unavailable('unavailable');
        }

        return $this->available(
            href: '/app/chat/' . $item->getId(),
            title: $this->libraryTitle($item),
            object: 'conversation',
            description: p__('input-value', 'Conversation')
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function resolveAssistant(WorkFolderLinkEntity $link): array
    {
        try {
            $assistant = $this->assistants->ofId($link->getResourceId());
        } catch (AssistantNotFoundException) {
            return $this->unavailable('removed');
        }

        if (!$this->sameWorkspace($link->getFolder()->getWorkspace(), $assistant->getWorkspace())) {
            return $this->unavailable('unavailable');
        }

        return $this->available(
            href: '/app/assistants/' . $assistant->getId(),
            title: $assistant->getName()->value,
            object: 'assistant',
            description: $assistant->getDescription()->value ?: 'Assistant'
        );
    }

    /**
     * @param class-string<AbstractDataUnitEntity> $expectedClass
     * @return array<string,mixed>
     */
    private function resolveDataUnit(WorkFolderLinkEntity $link, string $expectedClass): array
    {
        try {
            $unit = $this->dataUnits->ofId($link->getResourceId());
        } catch (DataUnitNotFoundException) {
            return $this->unavailable('removed');
        }

        if (
            !($unit instanceof $expectedClass)
            || !$this->sameWorkspace($link->getFolder()->getWorkspace(), $unit->getWorkspace())
        ) {
            return $this->unavailable('unavailable');
        }

        $type = $unit instanceof FileUnitEntity ? 'file' : 'link';
        $title = $this->dataUnitTitle($unit);
        $query = $title ? '&query=' . rawurlencode($title) : '';

        return $this->available(
            href: '/app/sources?type=' . $type . $query,
            title: $title,
            object: $unit instanceof FileUnitEntity ? 'file_unit' : 'link_unit',
            description: $unit instanceof FileUnitEntity ? __('File source') : __('Link source')
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function resolveLibraryItem(
        WorkFolderLinkEntity $link,
        ?UserEntity $user,
    ): array {
        try {
            $item = $this->libraryItems->ofId($link->getResourceId());
        } catch (LibraryItemNotFoundException) {
            return $this->unavailable('unavailable');
        }

        if (!$this->canResolveLibraryItem($link, $item, $user)) {
            return $this->unavailable('unavailable');
        }

        return $this->available(
            href: $this->libraryHref($item),
            title: $this->libraryTitle($item),
            object: $this->libraryObject($item),
            description: $this->libraryDescription($item)
        );
    }

    private function sameWorkspace(WorkspaceEntity $folderWorkspace, ?WorkspaceEntity $resourceWorkspace): bool
    {
        return $resourceWorkspace === null
            || $folderWorkspace->getId()->equals($resourceWorkspace->getId());
    }

    private function canResolveLibraryItem(
        WorkFolderLinkEntity $link,
        AbstractLibraryItemEntity $item,
        ?UserEntity $user,
    ): bool {
        $workspace = $link->getFolder()->getWorkspace();
        if (
            $item->hasMeta('coach_runtime')
            || !$this->sameWorkspace($workspace, $item->getWorkspace())
        ) {
            return false;
        }

        if ($user !== null) {
            return ($this->libraryReadPolicy ??= new LibraryItemReadPolicy())
                ->isGranted($user, $item, $workspace);
        }

        // Global/background resolution has no user identity. Never expose a
        // PRIVATE item there; it must remain owner-scoped.
        return $item->getVisibility() !== Visibility::PRIVATE;
    }

    private function libraryHref(AbstractLibraryItemEntity $item): string
    {
        $id = (string) $item->getId();

        return match (true) {
            $item instanceof DocumentEntity => '/app/editor/' . $id,
            $item instanceof CodeDocumentEntity => '/app/coder/' . $id,
            $item instanceof ImageEntity => '/app/imagine/' . $id,
            $item instanceof VideoEntity => '/app/video/' . $id,
            $item instanceof TranscriptionEntity => '/app/transcriber/' . $id,
            $item instanceof SpeechEntity => '/app/voiceover/' . $id,
            $item instanceof ConversationEntity => '/app/chat/' . $id,
            $item instanceof IsolatedVoiceEntity => '/app/voice-isolator/' . $id,
            $item instanceof ClassificationEntity => '/app/classifier/' . $id,
            $item instanceof CompositionEntity => '/app/composer/' . $id,
            $item instanceof MemoryEntity => '/app/library',
            default => '/app/library',
        };
    }

    private function libraryObject(AbstractLibraryItemEntity $item): string
    {
        return match (true) {
            $item instanceof DocumentEntity => 'document',
            $item instanceof CodeDocumentEntity => 'code_document',
            $item instanceof ImageEntity => 'image',
            $item instanceof VideoEntity => 'video',
            $item instanceof TranscriptionEntity => 'transcription',
            $item instanceof SpeechEntity => 'speech',
            $item instanceof ConversationEntity => 'conversation',
            $item instanceof IsolatedVoiceEntity => 'isolated_voice',
            $item instanceof ClassificationEntity => 'classification',
            $item instanceof CompositionEntity => 'composition',
            $item instanceof MemoryEntity => 'memory',
            default => 'library_item',
        };
    }

    private function libraryDescription(AbstractLibraryItemEntity $item): string
    {
        return match (true) {
            $item instanceof DocumentEntity => __('Writer document'),
            $item instanceof CodeDocumentEntity => __('Coder document'),
            $item instanceof ImageEntity => __('Image'),
            $item instanceof VideoEntity => __('Vidéo'),
            $item instanceof TranscriptionEntity => __('Réunion'),
            $item instanceof SpeechEntity => __('Voix off'),
            $item instanceof ConversationEntity => p__('input-value', 'Conversation'),
            $item instanceof IsolatedVoiceEntity => __('Voix isolée'),
            $item instanceof ClassificationEntity => __('Classifier item'),
            $item instanceof CompositionEntity => __('Musique'),
            $item instanceof MemoryEntity => __('Memory'),
            default => p__('input-value', 'Library item'),
        };
    }

    private function libraryTitle(AbstractLibraryItemEntity $item): ?string
    {
        return $item->getTitle()->value ?: null;
    }

    private function dataUnitTitle(AbstractDataUnitEntity $unit): ?string
    {
        return $unit->getTitle()->value ?: null;
    }

    /**
     * @return array<string,mixed>
     */
    private function available(
        string $href,
        ?string $title,
        string $object,
        string $description
    ): array {
        return [
            'is_available' => true,
            'href' => $href,
            'title' => $title,
            'object' => $object,
            'description' => $description,
            'unavailable_reason' => null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function unavailable(string $reason): array
    {
        return [
            'is_available' => false,
            'href' => null,
            'title' => null,
            'object' => null,
            'description' => null,
            'unavailable_reason' => $reason,
        ];
    }
}
