<?php

declare(strict_types=1);

namespace Access\Application\Services;

use DateTimeImmutable;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

final class ResourceTrashService
{
    public function __construct(
        private AccessDecisionService $access,
        private AccessResourceDescriptorFactory $descriptors,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private ResourceAccessGrantRepositoryInterface $grants,
        private DeleteLibraryItemCommandHandler $deleteItem,
    ) {
    }

    public function trash(UserEntity $actor, object $resource): void
    {
        $this->apply($actor, $resource, AccessCapability::TRASH, 'trash');
    }

    public function restore(UserEntity $actor, object $resource): void
    {
        $this->apply($actor, $resource, AccessCapability::RESTORE, 'restore');
    }

    public function purge(UserEntity $actor, object $resource): void
    {
        if (!$this->access->isGranted(AccessCapability::PURGE, $actor, $resource)) {
            throw new DomainException('Only the owner or an administrator can purge this resource.');
        }
        $descriptor = $this->descriptors->describe($resource);
        $this->em->getConnection()->transactional(function () use ($resource, $descriptor, $actor): void {
            if ($resource instanceof WorkFolderEntity) {
                $this->removeFolderTree($resource);
            } else {
                $this->removeGrants($descriptor->type, $descriptor->id);
                $this->remove($resource);
            }
            $this->em->flush();
            $this->record('access.resource_purge', $actor, $descriptor);
        });
    }

    private function apply(
        UserEntity $actor,
        object $resource,
        AccessCapability $capability,
        string $method,
    ): void {
        if (!$this->access->isGranted($capability, $actor, $resource)) {
            throw new DomainException('The actor cannot change this resource lifecycle state.');
        }
        if (!method_exists($resource, $method)) {
            throw new DomainException('This resource does not support the trash lifecycle.');
        }

        $descriptor = $this->descriptors->describe($resource);
        $this->em->getConnection()->transactional(function () use ($method, $resource, $actor, $descriptor): void {
            $this->change($resource, $method, $actor);
            $this->em->flush();
            $this->record('access.resource_' . $method, $actor, $descriptor);
        });
    }

    /** A folder goes with its tree (10/11); any other resource alone. */
    private function change(object $resource, string $method, UserEntity $actor): void
    {
        if ($resource instanceof WorkFolderEntity) {
            $method === 'trash' ? $this->trashFolderTree($resource, $actor) : $this->restoreFolderTree($resource);

            return;
        }
        $method === 'trash' ? $resource->trash($actor) : $resource->restore();
    }

    /**
     * A folder goes to the trash with what is under it (Yves, 10/11): a client's projects no longer stay in the
     * list on their own. Those already in the trash keep their own date.
     */
    private function trashFolderTree(WorkFolderEntity $folder, UserEntity $actor, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable();
        $folder->trash($actor, $now);
        foreach ($folder->getChildren() as $child) {
            if (!$child->isTrashed()) {
                $this->trashFolderTree($child, $actor, $now);
            }
        }
    }

    /** Restored, a folder brings back what went to the trash with it, not what was there before. */
    private function restoreFolderTree(WorkFolderEntity $folder, ?string $trashedAt = null): void
    {
        $trashedAt ??= $folder->getDeletedAt()?->format('Y-m-d H:i:s');
        $folder->restore();
        foreach ($folder->getChildren() as $child) {
            if ($trashedAt !== null && $child->getDeletedAt()?->format('Y-m-d H:i:s') === $trashedAt) {
                $this->restoreFolderTree($child, $trashedAt);
            }
        }
    }

    private function removeFolderTree(WorkFolderEntity $folder): void
    {
        foreach ($folder->getChildren() as $child) {
            $this->removeFolderTree($child);
        }
        foreach ($folder->getLinks() as $link) {
            $this->grants->removeOrigin(WorkFolderLinkAccessService::origin($link));
        }
        foreach (
            [
            [AbstractLibraryItemEntity::class, 'workFolder', ResourceType::LIBRARY_ITEM],
            [VisualStudioProjectEntity::class, 'workFolder', ResourceType::VISUAL_STUDIO_PROJECT],
            [ClientPresentationEntity::class, 'folder', ResourceType::CLIENT_PRESENTATION],
            ] as [$class, $field, $type]
        ) {
            $resources = $this->em->createQueryBuilder()
                ->select('resource')
                ->from($class, 'resource')
                ->where('resource.' . $field . ' = :folder')
                // As bytes: the entity never matched its binary id, and nothing inside was purged (27/10).
                ->setParameter('folder', $folder->getId()->getValue()->getBytes(), \Doctrine\DBAL\ParameterType::BINARY)
                ->getQuery()
                ->getResult();
            foreach ($resources as $resource) {
                $this->removeGrants($type, $resource->getId());
                $this->remove($resource);
            }
        }
        $this->removeGrants(ResourceType::WORK_FOLDER, $folder->getId());
        $this->em->remove($folder);
    }

    /**
     * A library item leaves through its delete command: a bare remove drops the row and leaves the item's files on
     * the storage (a meeting's audio) and its vectors in the index (26/11).
     */
    private function remove(object $resource): void
    {
        $resource instanceof AbstractLibraryItemEntity
            ? $this->deleteItem->handle(new DeleteLibraryItemCommand($resource))
            : $this->em->remove($resource);
    }

    private function removeGrants(ResourceType $type, \Shared\Domain\ValueObjects\Id $id): void
    {
        foreach ($this->grants->ofResource($type, $id) as $grant) {
            $this->grants->remove($grant);
        }
    }

    private function record(
        string $event,
        UserEntity $actor,
        \Access\Domain\Services\AccessResourceDescriptor $descriptor,
    ): void {
        $this->audit->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $actor->getId(),
            $descriptor->type->value,
            (string) $descriptor->id,
            $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
        );
    }
}
