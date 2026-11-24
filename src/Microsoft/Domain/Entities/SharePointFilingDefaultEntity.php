<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Where « Ranger dans SharePoint » opens for the work of a Projet (24/11): a
 * folder of a connected library. Only a starting point: the person still
 * picks, and SharePoint still decides what they may open and write.
 * Nothing is imported or bound.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_filing_default')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_FILING_DEFAULT_FOLDER', columns: ['work_folder_id'])]
class SharePointFilingDefaultEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\OneToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'work_folder_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $workFolder;
    #[ORM\ManyToOne(targetEntity: SharePointDriveSelectionEntity::class)]
    #[ORM\JoinColumn(name: 'drive_selection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SharePointDriveSelectionEntity $drive;
    #[ORM\Column(name: 'folder_item_id', type: Types::STRING, length: 255)] private string $folderItemId;
    #[ORM\Column(name: 'display_path', type: Types::STRING, length: 1024)] private string $displayPath;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkFolderEntity $workFolder,
        SharePointDriveSelectionEntity $drive,
        string $folderItemId,
        string $displayPath,
    ) {
        $this->id = new Id();
        $this->workspace = $workFolder->getWorkspace();
        $this->workFolder = $workFolder;
        $this->createdAt = new DateTimeImmutable();
        $this->point($drive, $folderItemId, $displayPath);
    }

    public function point(SharePointDriveSelectionEntity $drive, string $folderItemId, string $displayPath): void
    {
        if (
            !$drive->getWorkspace()->getId()->equals($this->workspace->getId())
            || $folderItemId === '' || strlen($folderItemId) > 255
        ) {
            throw new DomainException('Invalid default SharePoint folder.');
        }
        $this->drive = $drive;
        $this->folderItemId = $folderItemId;
        $this->displayPath = mb_substr($displayPath, 0, 1024);
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getWorkFolder(): WorkFolderEntity
    {
        return $this->workFolder;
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
}
