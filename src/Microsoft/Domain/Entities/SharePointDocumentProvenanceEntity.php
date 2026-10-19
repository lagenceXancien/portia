<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_document_provenance')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_SP_PROVENANCE_VERSION',
    columns: ['workspace_id', 'drive_selection_id', 'item_id', 'source_version'],
)]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est chargee depuis le cockpit RAG. Les entites ORM relationnelles ne doivent
// donc pas etre finalisees, meme si leur API publique reste encapsulee.
class SharePointDocumentProvenanceEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'work_folder_id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $workFolder;
    #[ORM\ManyToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointBindingEntity $binding;
    #[ORM\ManyToOne(targetEntity: SharePointSiteConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'site_connection_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointSiteConnectionEntity $site;
    #[ORM\ManyToOne(targetEntity: SharePointDriveSelectionEntity::class)]
    #[ORM\JoinColumn(name: 'drive_selection_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointDriveSelectionEntity $drive;
    #[ORM\ManyToOne(targetEntity: FileUnitEntity::class)]
    #[ORM\JoinColumn(name: 'data_unit_id', nullable: true, onDelete: 'SET NULL')]
    private ?FileUnitEntity $dataUnit;
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $actor;
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'previous_version_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $previousVersion;
    #[ORM\Column(name: 'item_id', type: Types::STRING, length: 255)] private string $itemId;
    #[ORM\Column(name: 'source_name', type: Types::STRING, length: 255)] private string $sourceName;
    #[ORM\Column(name: 'web_url', type: Types::STRING, length: 2048)] private string $webUrl;
    #[ORM\Column(name: 'source_etag', type: Types::STRING, length: 255, nullable: true)] private ?string $etag;
    #[ORM\Column(name: 'source_ctag', type: Types::STRING, length: 255, nullable: true)] private ?string $ctag;
    #[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64)] private string $contentHash;
    #[ORM\Column(name: 'source_size', type: Types::BIGINT)] private int $size;
    #[ORM\Column(name: 'mime_type', type: Types::STRING, length: 127)] private string $mimeType;
    #[ORM\Column(name: 'source_modified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $sourceModifiedAt;
    #[ORM\Column(name: 'access_mode', type: Types::STRING, enumType: GraphAccessMode::class, length: 16)]
    private GraphAccessMode $accessMode;
    #[ORM\Column(name: 'application_id', type: Types::STRING, length: 36)] private string $applicationId;
    #[ORM\Column(name: 'pipeline_version', type: Types::STRING, length: 32)] private string $pipelineVersion;
    #[ORM\Column(name: 'source_version', type: Types::INTEGER)] private int $sourceVersion;
    #[ORM\Column(type: Types::STRING, enumType: SharePointProvenanceState::class, length: 24)]
    private SharePointProvenanceState $state = SharePointProvenanceState::CURRENT;
    #[ORM\Column(name: 'source_untrusted', type: Types::BOOLEAN)] private bool $sourceUntrusted = true;
    #[ORM\Column(name: 'imported_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $importedAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        SharePointBindingEntity $binding,
        ?FileUnitEntity $dataUnit,
        ?UserEntity $actor,
        string $itemId,
        string $webUrl,
        ?string $etag,
        ?string $ctag,
        string $contentHash,
        int $size,
        string $mimeType,
        ?DateTimeImmutable $sourceModifiedAt,
        string $applicationId,
        int $sourceVersion,
        ?self $previousVersion = null,
        string $pipelineVersion = 'sharepoint-rag-v1',
        ?string $sourceName = null,
    ) {
        $workspace = $binding->getWorkspace();
        if (
            !$binding->getWorkFolder()->getWorkspace()->getId()->equals($workspace->getId())
            || ($dataUnit !== null && !$dataUnit->getWorkspace()?->getId()->equals($workspace->getId()))
            || $itemId === ''
            || preg_match('/^[a-f0-9]{64}$/', $contentHash) !== 1
            || $size < 0
            || $sourceVersion < 1
            || ($previousVersion !== null && !$previousVersion->workspace->getId()->equals($workspace->getId()))
        ) {
            throw new DomainException('SharePoint provenance ownership is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->workFolder = $binding->getWorkFolder();
        $this->binding = $binding;
        $this->site = $binding->getSite();
        $this->drive = $binding->getDrive();
        $this->dataUnit = $dataUnit;
        $this->actor = $actor;
        $this->previousVersion = $previousVersion;
        $this->itemId = $itemId;
        $derivedName = $sourceName ?? ($dataUnit?->getTitle()->value ?? '');
        $this->sourceName = mb_substr(trim($derivedName) !== '' ? $derivedName : 'Source SharePoint', 0, 255);
        $this->webUrl = $webUrl;
        $this->etag = $etag;
        $this->ctag = $ctag;
        $this->contentHash = $contentHash;
        $this->size = $size;
        $this->mimeType = $mimeType;
        $this->sourceModifiedAt = $sourceModifiedAt;
        $this->accessMode = GraphAccessMode::DELEGATED;
        $this->applicationId = $applicationId;
        $this->sourceVersion = $sourceVersion;
        $this->pipelineVersion = $pipelineVersion;
        $this->importedAt = new DateTimeImmutable();
        $this->updatedAt = $this->importedAt;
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
    public function getBinding(): SharePointBindingEntity
    {
        return $this->binding;
    }
    public function getSite(): SharePointSiteConnectionEntity
    {
        return $this->site;
    }
    public function getDrive(): SharePointDriveSelectionEntity
    {
        return $this->drive;
    }
    public function getDataUnit(): ?FileUnitEntity
    {
        return $this->dataUnit;
    }
    public function getSourceName(): string
    {
        return $this->sourceName;
    }
    public function detachLegacyDataUnit(): void
    {
        $this->dataUnit = null;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function getActor(): ?UserEntity
    {
        return $this->actor;
    }
    public function getPreviousVersion(): ?self
    {
        return $this->previousVersion;
    }
    public function getItemId(): string
    {
        return $this->itemId;
    }
    public function getWebUrl(): string
    {
        return $this->webUrl;
    }
    public function getEtag(): ?string
    {
        return $this->etag;
    }
    public function getCtag(): ?string
    {
        return $this->ctag;
    }
    public function getContentHash(): string
    {
        return $this->contentHash;
    }
    public function getSize(): int
    {
        return $this->size;
    }
    public function getMimeType(): string
    {
        return $this->mimeType;
    }
    public function getSourceModifiedAt(): ?DateTimeImmutable
    {
        return $this->sourceModifiedAt;
    }
    public function getAccessMode(): GraphAccessMode
    {
        return $this->accessMode;
    }
    public function getApplicationId(): string
    {
        return $this->applicationId;
    }
    public function getPipelineVersion(): string
    {
        return $this->pipelineVersion;
    }
    public function getSourceVersion(): int
    {
        return $this->sourceVersion;
    }
    public function getState(): SharePointProvenanceState
    {
        return $this->state;
    }
    public function isSourceUntrusted(): bool
    {
        return $this->sourceUntrusted;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function markSourceChanged(): void
    {
        $this->transition(SharePointProvenanceState::SOURCE_CHANGED);
    }
    public function markSourceMissing(): void
    {
        $this->transition(SharePointProvenanceState::SOURCE_MISSING);
    }
    public function markAccessRevoked(): void
    {
        $this->transition(SharePointProvenanceState::ACCESS_REVOKED);
    }
    public function markLocalDeleted(): void
    {
        $this->transition(SharePointProvenanceState::DELETED_LOCAL);
    }

    private function transition(SharePointProvenanceState $state): void
    {
        $this->state = $state;
        $this->updatedAt = new DateTimeImmutable();
    }
}
