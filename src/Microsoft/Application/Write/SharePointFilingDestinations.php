<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointFilingDefaultEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Where « Ranger dans SharePoint » can go (24/11): the libraries the
 * workspace owner connected on sites that allow writing, and the default
 * folder a Projet remembers. Which folders a person sees inside a library
 * is SharePoint's answer, read with their own account.
 */
final class SharePointFilingDestinations
{
    public function __construct(
        private EntityManagerInterface $em,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
    ) {
    }

    /**
     * @return array{linked: bool, libraries: list<SharePointDriveSelectionEntity>}
     *   linked: the person has a Microsoft account linked for at least one usable library
     */
    public function libraries(WorkspaceEntity $workspace, UserEntity $actor): array
    {
        $libraries = [];
        $linked = false;
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $connection) {
            if ($connection->getDelegatedClientId() === null) {
                continue;
            }
            $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $actor);
            foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
                if (
                    !$site->isActive()
                    || $site->getDelegatedRole() !== SelectedGrantRole::WRITE
                    || $site->getServiceRole() !== SelectedGrantRole::READ
                ) {
                    continue;
                }
                foreach ($this->drives->listForWorkspaceSite($workspace->getId(), $site) as $drive) {
                    if ($drive->getState() === SharePointResourceState::ACTIVE && $drive->getRootItemId() !== null) {
                        $libraries[] = $drive;
                        $linked = $linked || ($identity !== null && $identity->isActive());
                    }
                }
            }
        }

        return ['linked' => $linked, 'libraries' => $libraries];
    }

    /** A usable library of the workspace, or null. */
    public function library(WorkspaceEntity $workspace, UserEntity $actor, Id $driveId): ?SharePointDriveSelectionEntity
    {
        foreach ($this->libraries($workspace, $actor)['libraries'] as $drive) {
            if ($drive->getId()->equals($driveId)) {
                return $drive;
            }
        }

        return null;
    }

    /** The default folder of the Projet holding this folder (a folder inside a Projet shares its Projet's). */
    public function defaultFor(WorkFolderEntity $folder): ?SharePointFilingDefaultEntity
    {
        return $this->em->getRepository(SharePointFilingDefaultEntity::class)
            ->findOneBy(['workFolder' => $folder->getRootProject() ?? $folder]);
    }

    public function setDefault(
        WorkFolderEntity $folder,
        SharePointDriveSelectionEntity $drive,
        string $folderItemId,
        string $displayPath,
    ): SharePointFilingDefaultEntity {
        $project = $folder->getRootProject() ?? $folder;
        $default = $this->defaultFor($project);
        if ($default === null) {
            $default = new SharePointFilingDefaultEntity($project, $drive, $folderItemId, $displayPath);
            $this->em->persist($default);
        } else {
            $default->point($drive, $folderItemId, $displayPath);
        }
        $this->em->flush();

        return $default;
    }

    public function clearDefault(WorkFolderEntity $folder): void
    {
        $default = $this->defaultFor($folder);
        if ($default !== null) {
            $this->em->remove($default);
            $this->em->flush();
        }
    }
}
