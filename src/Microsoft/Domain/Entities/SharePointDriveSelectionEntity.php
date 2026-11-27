<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_drive_selection')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_DRIVE_SITE_DRIVE', columns: ['site_connection_id', 'drive_id'])]
#[ORM\Index(name: 'IDX_SP_DRIVE_SITE', columns: ['site_connection_id'])]
class SharePointDriveSelectionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: SharePointSiteConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'site_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SharePointSiteConnectionEntity $site;
    #[ORM\Column(name: 'drive_id', type: Types::STRING, length: 255)] private string $driveId;
    #[ORM\Column(name: 'display_name', type: Types::STRING, length: 255)] private string $displayName;
    #[ORM\Column(name: 'web_url', type: Types::STRING, length: 2048)] private string $webUrl;
    #[ORM\Column(name: 'root_item_id', type: Types::STRING, length: 255, nullable: true)] private ?string $rootItemId;
    #[ORM\Column(name: 'root_etag', type: Types::STRING, length: 255, nullable: true)] private ?string $rootEtag;
    #[ORM\Column(type: Types::STRING, enumType: SharePointResourceState::class, length: 16)]
    private SharePointResourceState $state = SharePointResourceState::ACTIVE;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        SharePointSiteConnectionEntity $site,
        string $driveId,
        string $displayName,
        string $webUrl,
        SharePointUrlPolicy $urls,
        ?string $rootItemId = null,
        ?string $rootEtag = null,
    ) {
        if (!$site->isActive() || $driveId === '' || strlen($driveId) > 255 || $displayName === '') {
            throw new DomainException('Invalid SharePoint drive selection.');
        }
        $this->id = new Id();
        $this->workspace = $site->getWorkspace();
        $this->site = $site;
        $this->driveId = $driveId;
        $this->displayName = mb_substr($displayName, 0, 255);
        $this->webUrl = $urls->canonicalize($webUrl);
        $this->rootItemId = $rootItemId;
        $this->rootEtag = $rootEtag;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function getId(): Id
    {
        return $this->id;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getSite(): SharePointSiteConnectionEntity
    {
        return $this->site;
    }
    public function getDriveId(): string
    {
        return $this->driveId;
    }
    public function getDisplayName(): string
    {
        return $this->displayName;
    }
    public function getWebUrl(): string
    {
        return $this->webUrl;
    }
    public function getRootItemId(): ?string
    {
        return $this->rootItemId;
    }
    public function getRootEtag(): ?string
    {
        return $this->rootEtag;
    }
    public function getState(): SharePointResourceState
    {
        return $this->state;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    public function markStale(): void
    {
        $this->state = SharePointResourceState::STALE;
        $this->updatedAt = new DateTimeImmutable();
    }
}
