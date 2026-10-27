<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_binding')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_BINDING_WORK_FOLDER', columns: ['work_folder_id'])]
class SharePointBindingEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\OneToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'work_folder_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $workFolder;
    #[ORM\ManyToOne(targetEntity: SharePointSiteConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'site_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SharePointSiteConnectionEntity $site;
    #[ORM\ManyToOne(targetEntity: SharePointDriveSelectionEntity::class)]
    #[ORM\JoinColumn(name: 'drive_selection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SharePointDriveSelectionEntity $drive;
    #[ORM\Column(name: 'folder_item_id', type: Types::STRING, length: 255)] private string $folderItemId;
    #[ORM\Column(name: 'display_path', type: Types::STRING, length: 1024)] private string $displayPath;
    #[ORM\Column(name: 'etag', type: Types::STRING, length: 255, nullable: true)] private ?string $etag;
    #[ORM\Column(name: 'ctag', type: Types::STRING, length: 255, nullable: true)] private ?string $ctag;
    #[ORM\Column(type: Types::STRING, enumType: SharePointResourceState::class, length: 16)]
    private SharePointResourceState $state = SharePointResourceState::ACTIVE;
    /** False: only the files placed directly in the folder are imported. */
    #[ORM\Column(name: 'include_subfolders', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $includeSubfolders = true;
    #[ORM\Column(name: 'last_access_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastAccessAt = null;
    /** When SharePoint was last asked whether the folder is still there, under its name (lot 7). */
    #[ORM\Column(name: 'last_followed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastFollowedAt = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkFolderEntity $workFolder,
        SharePointSiteConnectionEntity $site,
        SharePointDriveSelectionEntity $drive,
        string $folderItemId,
        string $displayPath,
        ?string $etag = null,
        ?string $ctag = null,
        bool $includeSubfolders = true,
    ) {
        $workspace = $workFolder->getWorkspace();
        if (
            !$site->getWorkspace()->getId()->equals($workspace->getId())
            || !$drive->getWorkspace()->getId()->equals($workspace->getId())
            || !$drive->getSite()->getId()->equals($site->getId())
            || !$site->isActive()
            || $drive->getState() !== SharePointResourceState::ACTIVE
            || $folderItemId === ''
        ) {
            throw new DomainException('SharePoint binding ownership is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->workFolder = $workFolder;
        $this->site = $site;
        $this->drive = $drive;
        $this->folderItemId = $folderItemId;
        $this->displayPath = mb_substr($displayPath, 0, 1024);
        $this->etag = $etag;
        $this->ctag = $ctag;
        $this->includeSubfolders = $includeSubfolders;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getWorkFolder(): WorkFolderEntity
    {
        return $this->workFolder;
    }
    public function getSite(): SharePointSiteConnectionEntity
    {
        return $this->site;
    }
    public function getDrive(): SharePointDriveSelectionEntity
    {
        return $this->drive;
    }
    public function getFolderItemId(): string
    {
        return $this->folderItemId;
    }
    public function getDisplayPath(): string
    {
        return $this->displayPath;
    }
    public function includesSubfolders(): bool
    {
        return $this->includeSubfolders;
    }
    public function getState(): SharePointResourceState
    {
        return $this->state;
    }
    public function getEtag(): ?string
    {
        return $this->etag;
    }
    public function getCtag(): ?string
    {
        return $this->ctag;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    public function touchAccess(): void
    {
        $this->lastAccessAt = new DateTimeImmutable();
        $this->updatedAt = $this->lastAccessAt;
    }
    public function getLastFollowedAt(): ?DateTimeImmutable
    {
        return $this->lastFollowedAt;
    }

    /** SharePoint was asked about the folder; the answer, if any, was applied. */
    public function recordFollow(): void
    {
        $this->lastFollowedAt = new DateTimeImmutable();
        $this->updatedAt = $this->lastFollowedAt;
    }

    /** The folder moved or was renamed in SharePoint: the path it is shown under follows. */
    public function relocate(string $displayPath): void
    {
        $this->displayPath = $displayPath;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function markStale(): void
    {
        $this->state = SharePointResourceState::STALE;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function recordRevalidation(?string $etag, ?string $ctag): void
    {
        if ($this->state === SharePointResourceState::REVOKED) {
            throw new DomainException('A revoked SharePoint binding cannot be reactivated.');
        }
        $this->etag = $etag;
        $this->ctag = $ctag;
        $this->state = SharePointResourceState::ACTIVE;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function markDeleted(): void
    {
        $this->state = SharePointResourceState::DELETED;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function revoke(): void
    {
        $this->state = SharePointResourceState::REVOKED;
        $this->updatedAt = new DateTimeImmutable();
    }
}
