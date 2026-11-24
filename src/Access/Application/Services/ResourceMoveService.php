<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\ResourceType;
use Access\Domain\ValueObjects\PrincipalType;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderPlacement;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class ResourceMoveService
{
    public function __construct(
        private AccessDecisionService $access,
        private AccessResourceDescriptorFactory $descriptors,
        private ResourceAccessGrantRepositoryInterface $grants,
        private WorkFolderClosureService $closure,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private WorkFolderLinkGrantSynchronizer $linkSynchronizer,
    ) {
    }

    /** @return array<string,mixed> */
    public function preview(
        UserEntity $actor,
        object $resource,
        ?WorkFolderEntity $newFolder,
    ): array {
        $descriptor = $this->descriptors->describe($resource);
        if (!$this->access->isGranted(AccessCapability::MOVE, $actor, $resource, $descriptor->type)) {
            throw new DomainException('The actor cannot move this resource.');
        }
        if (
            $newFolder !== null
            && ($descriptor->workspace === null
                || !$newFolder->getWorkspace()->getId()->equals($descriptor->workspace->getId()))
        ) {
            throw new DomainException('The destination folder belongs to another workspace.');
        }
        if (
            $newFolder !== null
            && !$this->access->isGranted(AccessCapability::CREATE_CHILD, $actor, $newFolder)
        ) {
            throw new DomainException('The actor cannot create content in the destination folder.');
        }

        $this->assertSupportedMove($resource, $newFolder);
        $current = $this->audience($descriptor->folder);
        $next = $this->audience($newFolder);
        [$gained, $lost, $changed] = $this->diff(
            $current,
            $next,
            $descriptor->owner !== null ? PrincipalType::USER->value . ':' . (string) $descriptor->owner->getId() : null,
        );

        $identity = [
            'resource_type' => $descriptor->type->value,
            'resource_id' => (string) $descriptor->id,
            'from_folder_id' => $descriptor->folder ? (string) $descriptor->folder->getId() : null,
            'to_folder_id' => $newFolder ? (string) $newFolder->getId() : null,
            'gained' => $gained,
            'lost' => $lost,
            'changed' => $changed,
        ];

        return [
            'object' => 'resource_move_preview',
            ...$identity,
            'direct_grants_preserved' => true,
            'requires_confirmation' => $gained !== [] || $lost !== [] || $changed !== [],
            'fingerprint' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
        ];
    }

    public function move(
        UserEntity $actor,
        object $resource,
        ?WorkFolderEntity $newFolder,
        string $fingerprint,
    ): array {
        $preview = $this->preview($actor, $resource, $newFolder);
        if (!hash_equals((string) $preview['fingerprint'], trim($fingerprint))) {
            throw new DomainException('The access impact changed; preview and confirm the move again.');
        }

        $this->em->getConnection()->transactional(function () use ($resource, $newFolder, $actor, $preview): void {
            match (true) {
                $resource instanceof WorkFolderEntity => $resource->setParent($newFolder),
                $resource instanceof AbstractLibraryItemEntity => $resource->setWorkFolder($newFolder),
                $resource instanceof VisualStudioProjectEntity => $resource->setWorkFolder($newFolder),
                $resource instanceof ClientPresentationEntity && $newFolder !== null
                    => $resource->setFolder($newFolder),
                default => throw new DomainException('This resource cannot be moved into a work folder.'),
            };

            $this->em->flush();
            if ($resource instanceof WorkFolderEntity) {
                $this->closure->rebuildWorkspace($resource->getWorkspace());
                $this->linkSynchronizer->syncFolderTree($resource, $actor);
                $this->em->flush();
            }

            $descriptor = $this->descriptors->describe($resource);
            $this->audit->recordBestEffort(
                'access.resource_move',
                'success',
                'user',
                (string) $actor->getId(),
                $descriptor->type->value,
                (string) $descriptor->id,
                $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
                [
                    'from_folder_id' => $preview['from_folder_id'],
                    'to_folder_id' => $preview['to_folder_id'],
                    'gained_count' => count($preview['gained']),
                    'lost_count' => count($preview['lost']),
                    'changed_count' => count($preview['changed']),
                ],
            );
        });

        return $preview;
    }

    private function assertSupportedMove(object $resource, ?WorkFolderEntity $newFolder): void
    {
        if ($resource instanceof WorkFolderEntity) {
            if ($newFolder === $resource) {
                throw new DomainException('A work folder cannot contain itself.');
            }
            for ($ancestor = $newFolder; $ancestor !== null; $ancestor = $ancestor->getParent()) {
                if ($ancestor->getId()->equals($resource->getId())) {
                    throw new DomainException('A work folder cannot be moved below one of its descendants.');
                }
            }
            if (!(new WorkFolderPlacement())->allows($resource->getType(), $newFolder?->getType())) {
                throw new DomainException('A team stays at the top of the workspace.');
            }
            $sameWorkspace = $newFolder?->getWorkspace()->getId()->equals($resource->getWorkspace()->getId());
            if ($newFolder !== null && !$sameWorkspace) {
                throw new DomainException('A work folder cannot be moved to another workspace.');
            }
            return;
        }

        if ($resource instanceof ClientPresentationEntity && $newFolder === null) {
            throw new DomainException('A client presentation must remain attached to a folder.');
        }
        if (
            !$resource instanceof AbstractLibraryItemEntity
            && !$resource instanceof VisualStudioProjectEntity
            && !$resource instanceof ClientPresentationEntity
        ) {
            throw new DomainException('This resource cannot be moved into a work folder.');
        }
    }

    /** @return array<string,array{principal_type:string,principal_id:string,role:string}> */
    private function audience(?WorkFolderEntity $folder): array
    {
        $audience = [];
        $seen = [];
        $cut = false;
        while ($folder !== null) {
            $folderId = (string) $folder->getId();
            if (isset($seen[$folderId])) {
                throw new DomainException('A cycle exists in the work folder hierarchy.');
            }
            $seen[$folderId] = true;

            $owner = $folder->getOwner();
            if ($owner !== null) {
                $this->putAudience($audience, PrincipalType::USER, (string) $owner->getId(), AccessRole::MANAGER);
            }
            if ($cut) {
                // Above a folder reserved to certain people, only the owners still reach it.
                $folder = $folder->getParent();
                continue;
            }
            $hasWorkspaceGrant = false;
            foreach ($this->grants->ofResource(ResourceType::WORK_FOLDER, $folder->getId()) as $grant) {
                $this->putAudience(
                    $audience,
                    $grant->getPrincipalType(),
                    (string) $grant->getPrincipalId(),
                    $grant->getRole(),
                );
                $hasWorkspaceGrant = $hasWorkspaceGrant
                    || ($grant->getPrincipalType() === PrincipalType::WORKSPACE
                        && $grant->getPrincipalId()->equals($folder->getWorkspace()->getId()));
            }
            if ($hasWorkspaceGrant) {
                $this->putAudience(
                    $audience,
                    PrincipalType::USER,
                    (string) $folder->getWorkspace()->getOwner()->getId(),
                    AccessRole::MANAGER,
                );
            }
            $cut = $folder->isRestricted();
            $folder = $folder->getParent();
        }

        ksort($audience);
        return $audience;
    }

    /** @param array<string,array{principal_type:string,principal_id:string,role:string}> $audience */
    private function putAudience(
        array &$audience,
        PrincipalType $type,
        string $id,
        AccessRole $role,
    ): void {
        $key = $type->value . ':' . $id;
        $current = isset($audience[$key]) ? AccessRole::from(strtolower($audience[$key]['role'])) : null;
        $highest = AccessRole::highest($current, $role);
        $audience[$key] = [
            'principal_type' => strtoupper($type->value),
            'principal_id' => $id,
            'role' => strtoupper($highest->value),
        ];
    }

    /**
     * The resource's owner owns it wherever it sits: filing one's creation in one's project is no one « gaining
     * access » (lot 7 of « Projets », 18/11: « 1 personne gagne l'accès » named the person filing).
     *
     * @param array<string,array{principal_type:string,principal_id:string,role:string}> $current
     * @param array<string,array{principal_type:string,principal_id:string,role:string}> $next
     * @return array{0:list<array<string,string>>,1:list<array<string,string>>,2:list<array<string,mixed>>}
     */
    private function diff(array $current, array $next, ?string $ownerKey = null): array
    {
        if ($ownerKey !== null) {
            unset($current[$ownerKey], $next[$ownerKey]);
        }
        $gained = array_values(array_diff_key($next, $current));
        $lost = array_values(array_diff_key($current, $next));
        $changed = [];
        foreach (array_intersect_key($next, $current) as $key => $audience) {
            if ($audience['role'] === $current[$key]['role']) {
                continue;
            }
            $changed[] = [
                'principal_type' => $audience['principal_type'],
                'principal_id' => $audience['principal_id'],
                'from_role' => $current[$key]['role'],
                'to_role' => $audience['role'],
            ];
        }

        return [$gained, $lost, $changed];
    }
}
