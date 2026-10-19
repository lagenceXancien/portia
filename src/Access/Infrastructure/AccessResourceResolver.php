<?php

declare(strict_types=1);

namespace Access\Infrastructure;

use Access\Domain\ValueObjects\ResourceType;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Assistant\Domain\Entities\AssistantEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Preset\Domain\Entities\PresetEntity;
use Shared\Domain\ValueObjects\Id;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class AccessResourceResolver
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function resolve(ResourceType $type, Id $id): object
    {
        if ($type === ResourceType::AGENT_MISSION) {
            $row = (new \AgentWork\Infrastructure\Persistence\MissionStore($this->em->getConnection()))->get((string) $id);
            if ($row['kind'] !== 'mission') { throw new DomainException('Mission not found.'); }
            $workspace = $this->em->find(\Workspace\Domain\Entities\WorkspaceEntity::class, new Id($row['workspace_id']));
            $owner = $this->em->find(\User\Domain\Entities\UserEntity::class, new Id($row['owner_id']));
            if (!$workspace || !$owner) { throw new DomainException('Mission identity unavailable.'); }
            return new \AgentWork\Domain\MissionResource($id, $workspace, $owner);
        }
        $class = match ($type->canonical()) {
            ResourceType::WORK_FOLDER => WorkFolderEntity::class,
            ResourceType::LIBRARY_ITEM => AbstractLibraryItemEntity::class,
            ResourceType::ASSISTANT => AssistantEntity::class,
            ResourceType::PRESET => PresetEntity::class,
            ResourceType::VISUAL_STUDIO_PROJECT => VisualStudioProjectEntity::class,
            ResourceType::VOICE => VoiceEntity::class,
            ResourceType::DATA_UNIT => AbstractDataUnitEntity::class,
            ResourceType::CLIENT_PRESENTATION => ClientPresentationEntity::class,
            ResourceType::SOURCE => AbstractDataUnitEntity::class,
        };
        $resource = $this->em->find($class, $id);

        if (!is_object($resource)) {
            throw new DomainException('Access-controlled resource not found.');
        }

        return $resource;
    }
}
