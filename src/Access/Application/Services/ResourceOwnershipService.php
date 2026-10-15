<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Assistant\Domain\Entities\AssistantEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Preset\Domain\Entities\PresetEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use Voice\Domain\Entities\VoiceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class ResourceOwnershipService
{
    public function __construct(
        private AccessDecisionService $access,
        private AccessResourceDescriptorFactory $descriptors,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function transfer(UserEntity $actor, object $resource, UserEntity $newOwner): void
    {
        $descriptor = $this->descriptors->describe($resource);
        $workspace = $descriptor->workspace
            ?? throw new DomainException('System resources cannot be transferred.');
        if (!$this->access->isGranted(AccessCapability::TRANSFER, $actor, $resource)) {
            throw new DomainException('Only the owner or an administrator can transfer this resource.');
        }
        if (!$workspace->hasUser($newOwner)) {
            throw new DomainException('The new owner must belong to the resource workspace.');
        }

        $this->em->getConnection()->transactional(function () use (
            $resource,
            $newOwner,
            $workspace,
            $actor,
            $descriptor,
        ): void {
            match (true) {
                $resource instanceof WorkFolderEntity => $resource->setOwner($newOwner),
                $resource instanceof AbstractLibraryItemEntity => $resource->transferTo($newOwner),
                $resource instanceof AssistantEntity => $resource->setOwner($workspace, $newOwner),
                $resource instanceof PresetEntity => $resource->setOwner($workspace, $newOwner),
                $resource instanceof VisualStudioProjectEntity => $resource->transferTo($newOwner),
                $resource instanceof VoiceEntity => $resource->setOwner($workspace, $newOwner),
                $resource instanceof AbstractDataUnitEntity => $resource->setOwner($workspace, $newOwner),
                $resource instanceof ClientPresentationEntity => $resource->transferTo($newOwner),
                default => throw new DomainException('Unsupported ownership transfer.'),
            };

            $this->em->flush();
            $this->audit->recordBestEffort(
                'access.ownership_transfer',
                'success',
                'user',
                (string) $actor->getId(),
                $descriptor->type->value,
                (string) $descriptor->id,
                (string) $workspace->getId(),
                ['new_owner_ref' => hash('sha256', (string) $newOwner->getId())],
            );
        });
    }
}
