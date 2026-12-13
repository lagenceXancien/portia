<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\PublicationState;
use Access\Infrastructure\AccessResourceResolver;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ClassificationEntity;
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
use Preset\Domain\Entities\PresetEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;

class WorkFolderLinkResolver
{
    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private DataUnitRepositoryInterface $dataUnits,
        private AssistantRepositoryInterface $assistants,
        private ?LibraryItemReadPolicy $libraryReadPolicy = null,
        private ?AccessDecisionService $access = null,
        private ?AccessResourceResolver $accessResolver = null,
        private ?AccessResourceDescriptorFactory $descriptors = null,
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
            WorkFolderLinkType::ASSISTANT => $this->resolveAssistant($link, $user),
            WorkFolderLinkType::SOURCE => $this->resolveDataUnit($link, LinkUnitEntity::class, $user),
            WorkFolderLinkType::FILE => $this->resolveDataUnit($link, FileUnitEntity::class, $user),
            WorkFolderLinkType::LIBRARY_ITEM => $this->resolveLibraryItem($link, $user),
            WorkFolderLinkType::PRESET,
            WorkFolderLinkType::CANVAS,
            WorkFolderLinkType::VOICE,
            WorkFolderLinkType::CLIENT_PRESENTATION => $this->resolveGeneric($link, $user),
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

        // In the trash: gone from its project until restored, as any other creation (13/12).
        if ($item->isTrashed()) {
            return $this->unavailable('removed');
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
    private function resolveAssistant(WorkFolderLinkEntity $link, ?UserEntity $user): array
    {
        try {
            $assistant = $this->assistants->ofId($link->getResourceId());
        } catch (AssistantNotFoundException) {
            return $this->unavailable('removed');
        }

        $sameWorkspace = $this->sameWorkspace(
            $link->getFolder()->getWorkspace(),
            $assistant->getWorkspace(),
        );
        $public = $assistant->getVisibility() === Visibility::PUBLIC;
        if (!$sameWorkspace && !$public) {
            return $this->unavailable('unavailable');
        }

        if ($user !== null && $this->access !== null) {
            if (!$public && !$this->access->isGranted(AccessCapability::READ, $user, $assistant)) {
                return $this->unavailable('limited_access');
            }
        } elseif ($user === null && !$public) {
            return $this->unavailable('limited_access');
        }

        return $this->available(
            href: $public && (!$sameWorkspace || $user === null
                || !($this->access?->isGranted(AccessCapability::EDIT, $user, $assistant) ?? false))
                ? '/app/chat/' . $assistant->getId()
                : '/app/assistants/' . $assistant->getId(),
            title: $assistant->getName()->value,
            object: 'assistant',
            description: $assistant->getDescription()->value ?: 'Assistant'
        );
    }

    /**
     * @param class-string<AbstractDataUnitEntity> $expectedClass
     * @return array<string,mixed>
     */
    private function resolveDataUnit(
        WorkFolderLinkEntity $link,
        string $expectedClass,
        ?UserEntity $user,
    ): array {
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

        if ($user !== null && $this->access !== null) {
            if (!$this->access->isGranted(AccessCapability::READ, $user, $unit)) {
                return $this->unavailable('limited_access');
            }
        } elseif ($user === null && $unit->getVisibility() === Visibility::PRIVATE) {
            return $this->unavailable('limited_access');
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

        // In the trash: gone from its project until restored (lot 9 of « Projets », 19/11).
        if ($item->isTrashed()) {
            return $this->unavailable('removed');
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

    /** @return array<string,mixed> */
    private function resolveGeneric(WorkFolderLinkEntity $link, ?UserEntity $user): array
    {
        if ($this->accessResolver === null || $this->descriptors === null) {
            return $this->unavailable('unavailable');
        }

        try {
            $target = $this->accessResolver->resolve(
                $link->getType()->resourceType(),
                $link->getResourceId(),
            );
            $descriptor = $this->descriptors->describe($target, $link->getType()->resourceType());
        } catch (\Throwable) {
            return $this->unavailable('removed');
        }

        $sameWorkspace = $descriptor->workspace === null
            || $descriptor->workspace->getId()->equals($link->getFolder()->getWorkspace()->getId());
        $published = $descriptor->publication !== PublicationState::UNPUBLISHED;
        if (!$sameWorkspace && !$published) {
            return $this->unavailable('unavailable');
        }
        $publicHref = $published ? $this->genericPublicHref($target) : null;
        if ($user !== null && $this->access !== null) {
            if (!$this->access->isGranted(AccessCapability::READ, $user, $target, $descriptor->type)) {
                if ($publicHref === null) {
                    return $this->unavailable('limited_access');
                }
            }
        } elseif (!$published || $publicHref === null) {
            return $this->unavailable('limited_access');
        }

        return $this->available(
            $sameWorkspace && $user !== null
                && ($this->access?->isGranted(AccessCapability::READ, $user, $target, $descriptor->type) ?? false)
                    ? $this->genericHref($target)
                    : $publicHref,
            $this->genericTitle($target),
            $descriptor->type->value,
            $this->genericDescription($target),
        );
    }

    private function genericPublicHref(object $target): ?string
    {
        if ($target instanceof VisualStudioProjectEntity) {
            $metadata = $target->getMetadata() ?? [];
            $share = $metadata['read_only_share'] ?? null;
            if (
                is_array($share) && ($share['enabled'] ?? false) === true
                && is_string($share['token'] ?? null) && $share['token'] !== ''
            ) {
                return '/visual-studio/shared/' . $target->getId() . '/' . rawurlencode($share['token']);
            }
        }
        if ($target instanceof ClientPresentationEntity && $target->isPubliclyReadable()) {
            return '/p/' . rawurlencode((string) $target->getPublicToken());
        }

        return null;
    }

    private function genericHref(object $target): string
    {
        $id = (string) $target->getId();
        return match (true) {
            $target instanceof PresetEntity => '/app/promptkit/' . $id,
            $target instanceof VisualStudioProjectEntity => '/app/visual-studio?project=' . rawurlencode($id),
            $target instanceof VoiceEntity => '/app/voiceover?voice=' . rawurlencode($id),
            $target instanceof ClientPresentationEntity => '/app/presentations/' . $id,
            default => '/app',
        };
    }

    private function genericTitle(object $target): ?string
    {
        $title = match (true) {
            $target instanceof PresetEntity => $target->getTitle()->value,
            $target instanceof VisualStudioProjectEntity => $target->getTitle(),
            $target instanceof VoiceEntity => $target->getName()->value,
            $target instanceof ClientPresentationEntity => $target->getTitle(),
            default => null,
        };

        return is_string($title) && trim($title) !== '' ? $title : null;
    }

    private function genericDescription(object $target): string
    {
        return match (true) {
            $target instanceof PresetEntity => 'PromptKit',
            $target instanceof VisualStudioProjectEntity => 'Canvas',
            $target instanceof VoiceEntity => 'Voice',
            $target instanceof ClientPresentationEntity => 'Presentation',
            default => 'Resource',
        };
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
            if ($this->access !== null) {
                return $this->access->isGranted(AccessCapability::READ, $user, $item);
            }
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
            $item instanceof ImageEntity => '/app/imagine/' . $id,
            $item instanceof VideoEntity => '/app/video/' . $id,
            $item instanceof TranscriptionEntity => '/app/transcriber/' . $id,
            $item instanceof SpeechEntity => '/app/voiceover/' . $id,
            $item instanceof ConversationEntity => '/app/chat/' . $id,
            $item instanceof IsolatedVoiceEntity => '/app/voice-isolator/' . $id,
            $item instanceof ClassificationEntity => '/app/classifier/' . $id,
            $item instanceof CompositionEntity => '/app/composer/' . $id,
            $item instanceof MemoryEntity => '/app/library',
            // Un canvas se rouvre là où il a été écrit, comme depuis la Bibliothèque.
            $item instanceof ArtifactEntity && $item->getConversation() !== null
                => '/app/chat/' . $item->getConversation()->getId() . '?artifact=' . $id,
            default => '/app/library',
        };
    }

    private function libraryObject(AbstractLibraryItemEntity $item): string
    {
        return match (true) {
            $item instanceof DocumentEntity => 'document',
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
            $item instanceof ImageEntity => __('Image'),
            $item instanceof VideoEntity => __('Video'),
            $item instanceof TranscriptionEntity => __('Meeting'),
            $item instanceof SpeechEntity => __('Voice-over'),
            $item instanceof ConversationEntity => p__('input-value', 'Conversation'),
            $item instanceof IsolatedVoiceEntity => __('Isolated voice'),
            $item instanceof ClassificationEntity => __('Classifier item'),
            $item instanceof CompositionEntity => __('Music'),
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
