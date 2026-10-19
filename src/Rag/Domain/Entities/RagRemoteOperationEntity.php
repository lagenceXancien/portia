<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Rag\Domain\ValueObjects\RagOperationStatus;
use Rag\Domain\ValueObjects\RagOperationType;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'rag_remote_operation')]
#[ORM\UniqueConstraint(name: 'UNIQ_RAG_OPERATION_IDEMPOTENCY', columns: ['workspace_id', 'idempotency_key'])]
// Doctrine doit pouvoir generer un proxy lazy pour cette entite lorsqu'elle
// est atteinte depuis une metrique ou un document RAG. Les entites ORM
// relationnelles ne doivent donc pas etre finalisees.
class RagRemoteOperationEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: RagAssistantBindingEntity::class)]
    #[ORM\JoinColumn(name: 'assistant_id', nullable: false, onDelete: 'CASCADE')]
    private RagAssistantBindingEntity $assistant;
    #[ORM\ManyToOne(targetEntity: RagRemoteDocumentEntity::class)]
    #[ORM\JoinColumn(name: 'document_id', nullable: true, onDelete: 'CASCADE')]
    private ?RagRemoteDocumentEntity $document;
    #[ORM\Column(name: 'provider_operation_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $providerOperationId = null;
    #[ORM\Column(type: Types::STRING, enumType: RagOperationType::class, length: 24)]
    private RagOperationType $type;
    #[ORM\Column(type: Types::STRING, enumType: RagOperationStatus::class, length: 24)]
    private RagOperationStatus $status = RagOperationStatus::PENDING;
    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)] private string $idempotencyKey;
    #[ORM\Column(name: 'attempt_count', type: Types::INTEGER)] private int $attemptCount = 0;
    #[ORM\Column(name: 'ingestion_units', type: Types::INTEGER, nullable: true)] private ?int $ingestionUnits = null;
    #[ORM\Column(name: 'next_attempt_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $nextAttemptAt = null;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)]
    private ?string $errorCode = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;
    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $completedAt = null;

    public function __construct(
        RagAssistantBindingEntity $assistant,
        RagOperationType $type,
        string $idempotencyKey,
        ?RagRemoteDocumentEntity $document = null,
    ) {
        if (
            preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey) !== 1
            || ($document !== null && (
                !$document->getWorkspace()->getId()->equals($assistant->getWorkspace()->getId())
                || !$document->getAssistant()->getId()->equals($assistant->getId())
            ))
        ) {
            throw new DomainException('Managed RAG operation ownership is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $assistant->getWorkspace();
        $this->assistant = $assistant;
        $this->document = $document;
        $this->type = $type;
        $this->idempotencyKey = $idempotencyKey;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $document?->activateOperation($this->idempotencyKey);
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
    public function getDocument(): ?RagRemoteDocumentEntity
    {
        return $this->document;
    }
    public function getProviderOperationId(): ?string
    {
        return $this->providerOperationId;
    }
    public function getType(): RagOperationType
    {
        return $this->type;
    }
    public function getStatus(): RagOperationStatus
    {
        return $this->status;
    }
    public function getAttemptCount(): int
    {
        return $this->attemptCount;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getNextAttemptAt(): ?DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }
    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }
    public function getIngestionUnits(): ?int
    {
        return $this->ingestionUnits;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function controlsDocument(): bool
    {
        return $this->document !== null && $this->document->isActiveOperation($this->idempotencyKey);
    }

    public function markProcessing(string $providerOperationId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/', $providerOperationId) !== 1) {
            throw new DomainException('Invalid provider operation reference.');
        }
        $this->providerOperationId = $providerOperationId;
        $this->status = RagOperationStatus::PROCESSING;
        $this->attemptCount++;
        $this->touch();
    }

    public function scheduleRetry(DateTimeImmutable $nextAttemptAt, string $safeCode): void
    {
        $this->setSafeError($safeCode);
        $this->status = RagOperationStatus::RETRY_WAIT;
        $this->nextAttemptAt = $nextAttemptAt;
        $this->attemptCount++;
        $this->touch();
    }

    public function markUnknownOutcome(): void
    {
        $this->status = RagOperationStatus::UNKNOWN_OUTCOME;
        $this->touch();
    }

    public function complete(?int $ingestionUnits = null): void
    {
        if ($ingestionUnits !== null && $ingestionUnits < 0) {
            throw new DomainException('Invalid managed RAG usage.');
        }
        $this->ingestionUnits = $ingestionUnits;
        $this->status = RagOperationStatus::COMPLETED;
        $this->errorCode = null;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;

        // Keep the local document state consistent even if completion is
        // observed by the asynchronous worker rather than the HTTP request.
        if ($this->controlsDocument()) {
            if ($this->type === RagOperationType::DELETE_FILE) {
                $this->document->markDeleted();
            } elseif ($this->type === RagOperationType::UPSERT_FILE) {
                $this->document->markReady();
            }
        }
    }

    public function fail(string $safeCode): void
    {
        $this->setSafeError($safeCode);
        $this->status = RagOperationStatus::FAILED;
        $this->touch();
    }

    /**
     * Reopens a failed explicit operation with its original idempotency key.
     *
     * The caller has already made a fresh, intentional request. Keeping the
     * key lets the provider receive an idempotent upsert without creating a
     * second local operation for the same source version.
     */
    public function retry(): void
    {
        if ($this->status !== RagOperationStatus::FAILED) {
            throw new DomainException('Only failed managed RAG operations can be retried.');
        }
        $this->providerOperationId = null;
        $this->nextAttemptAt = null;
        $this->errorCode = null;
        $this->status = RagOperationStatus::PENDING;
        $this->document?->activateOperation($this->idempotencyKey);
        $this->touch();
    }

    private function setSafeError(string $safeCode): void
    {
        if (preg_match('/^[A-Z0-9_]{3,64}$/', $safeCode) !== 1) {
            throw new DomainException('Unsafe managed RAG operation error.');
        }
        $this->errorCode = $safeCode;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
