<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use DomainException;
use Doctrine\ORM\EntityManagerInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope as PresetScope;
use Voice\Domain\Entities\VoiceEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class AccessGrantManager
{
    public function __construct(
        private ResourceAccessGrantRepositoryInterface $grants,
        private AccessDecisionService $access,
        private AccessResourceDescriptorFactory $descriptors,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private WorkFolderLinkGrantSynchronizer $linkSynchronizer,
    ) {
    }

    public function setWorkspaceGrant(
        UserEntity $actor,
        object $resource,
        AccessRole $role,
        string $originKey = ResourceAccessGrantEntity::DIRECT_ORIGIN,
        ?ResourceType $type = null,
    ): ResourceAccessGrantEntity {
        $descriptor = $this->descriptors->describe($resource, $type);
        $workspace = $descriptor->workspace
            ?? throw new DomainException('System resources cannot be workspace-shared.');
        $this->assertCanShare($actor, $resource, $descriptor->type);
        $role = $role->asWorkspaceGrant();
        if ($role === AccessRole::COMMENTER && !$descriptor->supportsComments) {
            throw new DomainException('This resource does not support comments.');
        }

        $grant = $this->grants->findOne(
            $descriptor->type,
            $descriptor->id,
            PrincipalType::WORKSPACE,
            $workspace->getId(),
            $originKey,
        );
        if ($grant) {
            $grant->setRole($role);
        } else {
            $grant = new ResourceAccessGrantEntity(
                $workspace,
                $descriptor->type,
                $descriptor->id,
                PrincipalType::WORKSPACE,
                $workspace->getId(),
                $role,
                $actor,
                $originKey,
            );
            $this->grants->add($grant);
        }

        $this->em->getConnection()->transactional(function () use (
            $resource,
            $actor,
            $descriptor,
            $role,
            $originKey,
        ): void {
            if ($originKey === ResourceAccessGrantEntity::DIRECT_ORIGIN) {
                $this->dualWriteWorkspace($resource, true);
            }
            $this->grants->flush();
            if ($resource instanceof WorkFolderEntity) {
                $this->linkSynchronizer->syncFolderTree($resource, $actor);
                $this->grants->flush();
            }
            $this->record('access.workspace_grant_change', $actor, $descriptor, $role);
        });
        $this->access->invalidateCache();
        return $grant;
    }

    public function setUserGrant(
        UserEntity $actor,
        object $resource,
        UserEntity $member,
        AccessRole $role,
        string $originKey = ResourceAccessGrantEntity::DIRECT_ORIGIN,
        ?ResourceType $type = null,
    ): ResourceAccessGrantEntity {
        $descriptor = $this->descriptors->describe($resource, $type);
        $workspace = $descriptor->workspace
            ?? throw new DomainException('System resources cannot be member-shared.');
        $this->assertCanShare($actor, $resource, $descriptor->type);
        if (!$workspace->hasUser($member)) {
            throw new DomainException('The grantee must be a member of the resource workspace.');
        }
        $role = $role->asStoredGrant();
        if ($role === AccessRole::COMMENTER && !$descriptor->supportsComments) {
            throw new DomainException('This resource does not support comments.');
        }

        $grant = $this->grants->findOne(
            $descriptor->type,
            $descriptor->id,
            PrincipalType::USER,
            $member->getId(),
            $originKey,
        );
        if ($grant) {
            $grant->setRole($role);
        } else {
            $grant = new ResourceAccessGrantEntity(
                $workspace,
                $descriptor->type,
                $descriptor->id,
                PrincipalType::USER,
                $member->getId(),
                $role,
                $actor,
                $originKey,
            );
            $this->grants->add($grant);
        }

        $this->em->getConnection()->transactional(function () use (
            $resource,
            $actor,
            $descriptor,
            $role,
        ): void {
            $this->grants->flush();
            if ($resource instanceof WorkFolderEntity) {
                $this->linkSynchronizer->syncFolderTree($resource, $actor);
                $this->grants->flush();
            }
            $this->record('access.member_grant_change', $actor, $descriptor, $role);
        });
        $this->access->invalidateCache();
        return $grant;
    }

    public function removeGrant(
        UserEntity $actor,
        object $resource,
        PrincipalType $principalType,
        string $principalId,
        string $originKey = ResourceAccessGrantEntity::DIRECT_ORIGIN,
        ?ResourceType $type = null,
    ): bool {
        $descriptor = $this->descriptors->describe($resource, $type);
        $this->assertCanShare($actor, $resource, $descriptor->type);
        $grant = $this->grants->findOne(
            $descriptor->type,
            $descriptor->id,
            $principalType,
            new \Shared\Domain\ValueObjects\Id($principalId),
            $originKey,
        );
        if (!$grant) {
            return false;
        }

        $this->em->getConnection()->transactional(function () use (
            $grant,
            $resource,
            $actor,
            $descriptor,
            $principalType,
            $originKey,
        ): void {
            $this->grants->remove($grant);
            if (
                $principalType === PrincipalType::WORKSPACE
                && $originKey === ResourceAccessGrantEntity::DIRECT_ORIGIN
            ) {
                $this->dualWriteWorkspace($resource, false);
            }
            $this->grants->flush();
            if ($resource instanceof WorkFolderEntity) {
                $this->linkSynchronizer->syncFolderTree($resource, $actor);
                $this->grants->flush();
            }
            $this->record('access.grant_remove', $actor, $descriptor, $grant->getRole());
        });
        $this->access->invalidateCache();
        return true;
    }

    private function assertCanShare(UserEntity $actor, object $resource, ResourceType $type): void
    {
        if (!$this->access->isGranted(AccessCapability::SHARE, $actor, $resource, $type)) {
            throw new DomainException('The actor cannot manage sharing for this resource.');
        }
    }

    private function dualWriteWorkspace(object $resource, bool $shared): void
    {
        if (
            $resource instanceof AbstractLibraryItemEntity
            || $resource instanceof AssistantEntity
            || $resource instanceof VoiceEntity
            || $resource instanceof AbstractDataUnitEntity
        ) {
            if ($resource->getVisibility() !== Visibility::PUBLIC) {
                $resource->setVisibility($shared ? Visibility::WORKSPACE : Visibility::PRIVATE);
            }
            return;
        }

        if ($resource instanceof PresetEntity && $resource->getScope() !== PresetScope::SYSTEM) {
            $resource->setScope($shared ? PresetScope::WORKSPACE : PresetScope::USER);
        }
    }

    private function record(
        string $event,
        UserEntity $actor,
        \Access\Domain\Services\AccessResourceDescriptor $descriptor,
        AccessRole $role,
    ): void {
        $this->audit->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $actor->getId(),
            $descriptor->type->value,
            (string) $descriptor->id,
            $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
            ['role' => $role->value],
        );
    }
}
