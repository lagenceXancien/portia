<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Rag\Domain\ValueObjects\RagClassification;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'rag_remote_document')]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_DOCUMENT_ITEM', columns: ['workspace_id', 'binding_id', 'item_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_PROVIDER_FILE', columns: ['assistant_id', 'provider_file_id'])]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est atteinte depuis une operation RAG. Les entites ORM relationnelles ne
// doivent donc pas etre finalisees.
class RagRemoteDocumentEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: RagAssistantBindingEntity::class)]
    #[ORM\JoinColumn(name: 'assistant_id', nullable: false, onDelete: 'CASCADE')]
    private RagAssistantBindingEntity $assistant;
    #[ORM\ManyToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointBindingEntity $binding;
    #[ORM\ManyToOne(targetEntity: SharePointDocumentProvenanceEntity::class)]
    #[ORM\JoinColumn(name: 'provenance_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointDocumentProvenanceEntity $provenance;
    #[ORM\Column(name: 'provider_file_id', type: Types::STRING, length: 128)] private string $providerFileId;
    #[ORM\Column(name: 'tenant_id', type: Types::STRING, length: 36)] private string $tenantId;
    #[ORM\Column(name: 'site_id', type: Types::STRING, length: 255)] private string $siteId;
    #[ORM\Column(name: 'drive_id', type: Types::STRING, length: 255)] private string $driveId;
    #[ORM\Column(name: 'item_id', type: Types::STRING, length: 255)] private string $itemId;
    #[ORM\Column(name: 'source_etag', type: Types::STRING, length: 255, nullable: true)] private ?string $etag;
    #[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64)] private string $contentHash;
    #[ORM\Column(name: 'source_version', type: Types::INTEGER)] private int $version;
    #[ORM\Column(name: 'acl_version', type: Types::INTEGER)] private int $aclVersion;
    #[ORM\Column(type: Types::STRING, enumType: RagClassification::class, length: 16)]
    private RagClassification $classification;
    #[ORM\Column(type: Types::STRING, enumType: RagDocumentStatus::class, length: 24)]
    private RagDocumentStatus $status = RagDocumentStatus::PENDING;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)]
    private ?string $errorCode = null;
    #[ORM\Column(name: 'active_operation_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $activeOperationId = null;
    #[ORM\Column(name: 'imported_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $importedAt;
    #[ORM\Column(name: 'synced_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $syncedAt = null;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        RagAssistantBindingEntity $assistant,
        SharePointDocumentProvenanceEntity $provenance,
        string $providerFileId,
        string $tenantId,
        string $siteId,
        string $driveId,
        RagClassification $classification,
    ) {
        $workspace = $assistant->getWorkspace();
        $binding = $provenance->getBinding();
        if (
            !$provenance->getWorkspace()->getId()->equals($workspace->getId())
            || !$binding->getWorkspace()->getId()->equals($workspace->getId())
            || preg_match('/^[A-Za-z0-9_-]{1,128}$/', $providerFileId) !== 1
            || $tenantId === '' || $siteId === '' || $driveId === ''
        ) {
            throw new DomainException('Managed RAG document ownership is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->assistant = $assistant;
        $this->binding = $binding;
        $this->provenance = $provenance;
        $this->providerFileId = $providerFileId;
        $this->tenantId = $tenantId;
        $this->siteId = $siteId;
        $this->driveId = $driveId;
        $this->itemId = $provenance->getItemId();
        $this->etag = $provenance->getEtag();
        $this->contentHash = $provenance->getContentHash();
        $this->version = $provenance->getSourceVersion();
        $this->aclVersion = $workspace->getAuthzVersion();
        $this->classification = $classification;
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
    public function getAssistant(): RagAssistantBindingEntity
    {
        return $this->assistant;
    }
    public function getBinding(): SharePointBindingEntity
    {
        return $this->binding;
    }
    public function getProvenance(): SharePointDocumentProvenanceEntity
    {
        return $this->provenance;
    }
    public function getProviderFileId(): string
    {
        return $this->providerFileId;
    }
    public function getTenantId(): string
    {
        return $this->tenantId;
    }
    public function getSiteId(): string
    {
        return $this->siteId;
    }
    public function getDriveId(): string
    {
        return $this->driveId;
    }
    public function getItemId(): string
    {
        return $this->itemId;
    }
    public function getEtag(): ?string
    {
        return $this->etag;
    }
    public function getContentHash(): string
    {
        return $this->contentHash;
    }
    public function getVersion(): int
    {
        return $this->version;
    }
    public function getAclVersion(): int
    {
        return $this->aclVersion;
    }
    public function getClassification(): RagClassification
    {
        return $this->classification;
    }
    public function getStatus(): RagDocumentStatus
    {
        return $this->status;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    public function getImportedAt(): DateTimeImmutable
    {
        return $this->importedAt;
    }
    public function getSyncedAt(): ?DateTimeImmutable
    {
        return $this->syncedAt;
    }

    public function beginIndexing(): void
    {
        // The reconciliation worker can complete the same remote operation
        // while the initiating HTTP request is still unwinding. Never let
        // that stale request downgrade an already confirmed document.
        if ($this->status === RagDocumentStatus::READY) {
            return;
        }
        $this->transition(RagDocumentStatus::INDEXING);
    }
    public function activateOperation(string $operationId): void
    {
        $this->activeOperationId = (string) $operationId;
    }

    public function isActiveOperation(string $operationId): bool
    {
        return $this->activeOperationId !== null
            && hash_equals($this->activeOperationId, (string) $operationId);
    }
    public function markReady(): void
    {
        $this->status = RagDocumentStatus::READY;
        $this->errorCode = null;
        $this->syncedAt = new DateTimeImmutable();
        $this->updatedAt = $this->syncedAt;
    }
    public function markStale(): void
    {
        // A result already in flight can no longer publish this source.
        $this->activeOperationId = null;
        $this->transition(RagDocumentStatus::STALE);
    }
    public function markDeleting(): void
    {
        $this->transition(RagDocumentStatus::DELETING);
    }
    public function markDeleted(): void
    {
        $this->transition(RagDocumentStatus::DELETED);
    }
    public function markUnknownOutcome(): void
    {
        $this->transition(RagDocumentStatus::UNKNOWN_OUTCOME);
    }

    public function replaceSource(
        SharePointDocumentProvenanceEntity $provenance,
        RagClassification $classification,
    ): void {
        if (
            !$provenance->getWorkspace()->getId()->equals($this->workspace->getId())
            || !$provenance->getBinding()->getId()->equals($this->binding->getId())
            || !hash_equals($provenance->getItemId(), $this->itemId)
        ) {
            throw new DomainException('Managed RAG document replacement scope is inconsistent.');
        }
        $this->provenance = $provenance;
        $this->etag = $provenance->getEtag();
        $this->contentHash = $provenance->getContentHash();
        $this->version = $provenance->getSourceVersion();
        $this->aclVersion = $this->workspace->getAuthzVersion();
        $this->classification = $classification;
        $this->activeOperationId = null;
        $this->errorCode = null;
        $this->transition(RagDocumentStatus::PENDING);
    }

    public function fail(string $safeCode): void
    {
        if (preg_match('/^[A-Z0-9_]{3,64}$/', $safeCode) !== 1) {
            throw new DomainException('Unsafe managed RAG document error.');
        }
        $this->errorCode = $safeCode;
        $this->transition(RagDocumentStatus::FAILED);
    }

    private function transition(RagDocumentStatus $status): void
    {
        $this->status = $status;
        $this->updatedAt = new DateTimeImmutable();
    }
}
