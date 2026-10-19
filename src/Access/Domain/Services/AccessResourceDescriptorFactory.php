<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use DomainException;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class AccessResourceDescriptorFactory
{
    public function describe(object $resource, ?ResourceType $type = null): AccessResourceDescriptor
    {
        $detected = $this->detectType($resource);
        $type = ($type ?? $detected)->canonical();

        return new AccessResourceDescriptor(
            $resource,
            $type,
            $resource->getId(),
            $this->workspace($resource),
            $this->owner($resource),
            $this->folder($resource),
            $this->publication($resource),
            $resource instanceof DocumentEntity || $resource instanceof ClientPresentationEntity,
            method_exists($resource, 'isTrashed') && $resource->isTrashed(),
        );
    }

    public function detectType(object $resource): ResourceType
    {
        return match (true) {
            $resource instanceof \AgentWork\Domain\MissionResource => ResourceType::AGENT_MISSION,
            $resource instanceof WorkFolderEntity => ResourceType::WORK_FOLDER,
            $resource instanceof AbstractLibraryItemEntity => ResourceType::LIBRARY_ITEM,
            $resource instanceof AssistantEntity => ResourceType::ASSISTANT,
            $resource instanceof PresetEntity => ResourceType::PRESET,
            $resource instanceof VisualStudioProjectEntity => ResourceType::VISUAL_STUDIO_PROJECT,
            $resource instanceof VoiceEntity => ResourceType::VOICE,
            $resource instanceof AbstractDataUnitEntity => ResourceType::DATA_UNIT,
            $resource instanceof ClientPresentationEntity => ResourceType::CLIENT_PRESENTATION,
            default => throw new DomainException('Unsupported access-controlled resource: ' . $resource::class),
        };
    }

    private function workspace(object $resource): mixed
    {
        return method_exists($resource, 'getWorkspace') ? $resource->getWorkspace() : null;
    }

    private function owner(object $resource): mixed
    {
        if ($resource instanceof WorkFolderEntity) {
            return $resource->getOwner();
        }

        return method_exists($resource, 'getUser') ? $resource->getUser() : null;
    }

    private function folder(object $resource): ?WorkFolderEntity
    {
        return match (true) {
            $resource instanceof WorkFolderEntity => $resource->getParent(),
            $resource instanceof ClientPresentationEntity => $resource->getFolder(),
            $resource instanceof AbstractLibraryItemEntity,
            $resource instanceof VisualStudioProjectEntity => $resource->getWorkFolder(),
            default => null,
        };
    }

    private function publication(object $resource): PublicationState
    {
        if ($resource instanceof PresetEntity && $resource->getScope() === Scope::SYSTEM) {
            return PublicationState::SYSTEM;
        }

        if (
            method_exists($resource, 'getWorkspace')
            && method_exists($resource, 'getUser')
            && $resource->getWorkspace() === null
            && $resource->getUser() === null
        ) {
            return PublicationState::SYSTEM;
        }

        if ($resource instanceof ClientPresentationEntity && $resource->isPubliclyReadable()) {
            return PublicationState::PUBLIC_LINK;
        }

        if ($resource instanceof VisualStudioProjectEntity) {
            $metadata = $resource->getMetadata() ?? [];
            $share = is_array($metadata['read_only_share'] ?? null)
                ? $metadata['read_only_share']
                : [];

            return ($share['enabled'] ?? false) === true
                ? PublicationState::PUBLIC_LINK
                : PublicationState::UNPUBLISHED;
        }

        if (method_exists($resource, 'getVisibility')) {
            return $resource->getVisibility() === Visibility::PUBLIC
                ? PublicationState::PUBLIC
                : PublicationState::UNPUBLISHED;
        }

        return PublicationState::UNPUBLISHED;
    }
}
