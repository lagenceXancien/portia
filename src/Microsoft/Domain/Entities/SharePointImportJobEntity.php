<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_import_job')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_IMPORT_IDEMPOTENCY', columns: ['workspace_id', 'idempotency_key'])]
final class SharePointImportJobEntity
{
    public const MAX_ATTEMPTS = 4;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointBindingEntity $binding;
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $actor;
    #[ORM\ManyToOne(targetEntity: FileUnitEntity::class)]
    #[ORM\JoinColumn(name: 'data_unit_id', nullable: true, onDelete: 'SET NULL')]
    private ?FileUnitEntity $dataUnit = null;
    #[ORM\ManyToOne(targetEntity: SharePointDocumentProvenanceEntity::class)]
    #[ORM\JoinColumn(name: 'provenance_id', nullable: true, onDelete: 'SET NULL')]
    private ?SharePointDocumentProvenanceEntity $provenance = null;
    #[ORM\Column(name: 'item_id', type: Types::STRING, length: 255)] private string $itemId;
    #[ORM\Column(name: 'expected_etag', type: Types::STRING, length: 255, nullable: true)] private ?string $expectedEtag;
    #[ORM\Column(name: 'source_name', type: Types::STRING, length: 255)] private string $sourceName;
    #[ORM\Column(name: 'source_mime', type: Types::STRING, length: 127)] private string $sourceMime;
    #[ORM\Column(name: 'source_size', type: Types::BIGINT)] private int $sourceSize;
    #[ORM\Column(name: 'source_web_url', type: Types::STRING, length: 2048)] private string $sourceWebUrl;
    #[ORM\Column(name: 'source_ctag', type: Types::STRING, length: 255, nullable: true)] private ?string $sourceCtag;
    #[ORM\Column(name: 'source_modified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $sourceModifiedAt;
    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)] private string $idempotencyKey;
    #[ORM\Column(type: Types::STRING, enumType: SharePointImportState::class, length: 16)]
    private SharePointImportState $state = SharePointImportState::QUEUED;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)] private ?string $errorCode = null;
    #[ORM\Column(name: 'attempt_count', type: Types::INTEGER)] private int $attemptCount = 0;
    #[ORM\Column(name: 'downloaded_bytes', type: Types::BIGINT)] private int $downloadedBytes = 0;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;
    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $completedAt = null;
    #[ORM\Column(name: 'next_attempt_at', type: Types::DATETIME_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $nextAttemptAt = null;

    public function __construct(
        SharePointBindingEntity $binding,
        UserEntity $actor,
        string $itemId,
        ?string $expectedEtag,
        string $sourceName,
        string $sourceMime,
        int $sourceSize,
        string $sourceWebUrl,
        ?string $sourceCtag,
        ?DateTimeImmutable $sourceModifiedAt,
        string $idempotencyKey,
    ) {
        if ($itemId === '' || $sourceName === '' || $sourceSize < 0 || preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey) !== 1) {
            throw new DomainException('Invalid SharePoint import reservation.');
        }
        $this->id = new Id();
        $this->workspace = $binding->getWorkspace();
        $this->binding = $binding;
        $this->actor = $actor;
        $this->itemId = $itemId;
        $this->expectedEtag = $expectedEtag;
        $this->sourceName = mb_substr($sourceName, 0, 255);
        $this->sourceMime = mb_substr($sourceMime, 0, 127);
        $this->sourceSize = $sourceSize;
        $this->sourceWebUrl = $sourceWebUrl;
        $this->sourceCtag = $sourceCtag;
        $this->sourceModifiedAt = $sourceModifiedAt;
        $this->idempotencyKey = $idempotencyKey;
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
    public function getBinding(): SharePointBindingEntity
    {
        return $this->binding;
    }
    public function getActor(): ?UserEntity
    {
        return $this->actor;
    }
    public function getItemId(): string
    {
        return $this->itemId;
    }
    public function getExpectedEtag(): ?string
    {
        return $this->expectedEtag;
    }
    public function getSourceName(): string
    {
        return $this->sourceName;
    }
    public function getSourceMime(): string
    {
        return $this->sourceMime;
    }
    public function getSourceSize(): int
    {
        return $this->sourceSize;
    }
    public function getSourceWebUrl(): string
    {
        return $this->sourceWebUrl;
    }
    public function getSourceCtag(): ?string
    {
        return $this->sourceCtag;
    }
    public function getSourceModifiedAt(): ?DateTimeImmutable
    {
        return $this->sourceModifiedAt;
    }
    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }
    public function getState(): SharePointImportState
    {
        return $this->state;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getAttemptCount(): int
    {
        return $this->attemptCount;
    }
    public function getDownloadedBytes(): int
    {
        return $this->downloadedBytes;
    }
    public function getDataUnit(): ?FileUnitEntity
    {
        return $this->dataUnit;
    }
    public function detachLegacyDataUnit(): void
    {
        $this->dataUnit = null;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function getProvenance(): ?SharePointDocumentProvenanceEntity
    {
        return $this->provenance;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getNextAttemptAt(): ?DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    public function beginDownload(): void
    {
        if (!in_array($this->state, [SharePointImportState::QUEUED, SharePointImportState::RETRY_WAIT], true)) {
            throw new DomainException('Invalid SharePoint import transition.');
        }
        if ($this->state === SharePointImportState::RETRY_WAIT && !$this->isReadyForRetry()) {
            throw new DomainException('SharePoint import retry is not due.');
        }
        // A previous attempt's provenance cannot authorize or be cancelled by this one.
        $this->provenance = null;
        $this->state = SharePointImportState::DOWNLOADING;
        $this->nextAttemptAt = null;
        $this->updatedAt = new DateTimeImmutable();
        $this->attemptCount++;
    }
    public function isCurrentAttempt(int $attempt, ?SharePointImportState $expected = null): bool
    {
        return $attempt > 0 && $this->attemptCount === $attempt
            && ($expected === null || $this->state === $expected)
            && in_array($this->state, [SharePointImportState::DOWNLOADING, SharePointImportState::SCANNING,
                SharePointImportState::EXTRACTING, SharePointImportState::INDEXING], true);
    }

    /** Persist this before provider I/O, so cancellation can invalidate the exact attempt. */
    public function attachAttemptProvenance(SharePointDocumentProvenanceEntity $provenance, int $attempt): void
    {
        if (!$this->isCurrentAttempt($attempt, SharePointImportState::INDEXING)
            || !$provenance->getBinding()->getId()->equals($this->binding->getId())
            || $provenance->getItemId() !== $this->itemId
        ) {
            throw new DomainException('SharePoint attempt provenance is inconsistent.');
        }
        $this->provenance = $provenance;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function recordDownload(int $bytes): void
    {
        if ($bytes < 0) {
            throw new DomainException('Invalid SharePoint download result.');
        }
        $this->downloadedBytes = $bytes;
        $this->expectAndTransition(SharePointImportState::DOWNLOADING, SharePointImportState::SCANNING);
    }
    public function beginExtraction(): void
    {
        $this->expectAndTransition(SharePointImportState::SCANNING, SharePointImportState::EXTRACTING);
    }
    public function beginIndexing(): void
    {
        $this->expectAndTransition(SharePointImportState::EXTRACTING, SharePointImportState::INDEXING);
    }
    public function succeed(?FileUnitEntity $unit, SharePointDocumentProvenanceEntity $provenance): void
    {
        if ($this->state !== SharePointImportState::INDEXING) {
            throw new DomainException('SharePoint import cannot succeed from this state.');
        }
        $this->dataUnit = $unit;
        $this->provenance = $provenance;
        $this->state = SharePointImportState::SUCCEEDED;
        // A retried import that finally succeeds must not keep its last error.
        $this->errorCode = null;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;
    }
    public function fail(string $code): void
    {
        if (in_array($this->state, [SharePointImportState::SUCCEEDED, SharePointImportState::CANCELLED], true)) {
            return;
        }
        $this->errorCode = preg_match('/^[A-Z0-9_]{1,64}$/', $code) === 1 ? $code : 'IMPORT_FAILED';
        $this->state = SharePointImportState::FAILED;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;
    }
    public function retryLater(
        string $code,
        DateTimeImmutable $now,
        ?int $minimumDelaySeconds = null,
    ): void {
        if (
            in_array($this->state, [SharePointImportState::SUCCEEDED, SharePointImportState::FAILED, SharePointImportState::CANCELLED], true)
            || $this->attemptCount >= self::MAX_ATTEMPTS
        ) {
            $this->fail($this->attemptCount >= self::MAX_ATTEMPTS ? 'DEAD_LETTER' : $code);
            return;
        }
        $seconds = min(900, max(
            15 * (2 ** max(0, $this->attemptCount - 1)),
            $minimumDelaySeconds ?? 0,
        ));
        $this->errorCode = preg_match('/^[A-Z0-9_]{1,64}$/', $code) === 1 ? $code : 'IMPORT_RETRY';
        $this->state = SharePointImportState::RETRY_WAIT;
        $this->nextAttemptAt = $now->modify(sprintf('+%d seconds', $seconds));
        $this->completedAt = null;
        $this->updatedAt = $now;
    }
    public function isReadyForRetry(?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable();
        return $this->state === SharePointImportState::RETRY_WAIT
            && $this->nextAttemptAt !== null
            && $this->nextAttemptAt <= $now;
    }
    public function recoverInterrupted(DateTimeImmutable $now): void
    {
        if (
            !in_array(
                $this->state,
                [
                SharePointImportState::DOWNLOADING,
                SharePointImportState::SCANNING,
                SharePointImportState::EXTRACTING,
                SharePointImportState::INDEXING,
                ],
                true
            )
        ) {
            throw new DomainException('SharePoint import is not interrupted.');
        }
        $this->retryLater('WORKER_INTERRUPTED', $now);
    }

    /**
     * Starts a fresh attempt cycle for the same SharePoint version. Which
     * failures deserve a retry, and how often, is decided by
     * SharePointImportService; the entity only refuses work still in flight.
     */
    public function requeue(): void
    {
        if (!in_array($this->state, [SharePointImportState::FAILED, SharePointImportState::SUCCEEDED], true)) {
            throw new DomainException('Only a finished SharePoint import can be requeued.');
        }
        $this->state = SharePointImportState::QUEUED;
        $this->attemptCount = 0;
        $this->errorCode = null;
        $this->nextAttemptAt = null;
        $this->completedAt = null;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function cancel(): void
    {
        if ($this->state === SharePointImportState::CANCELLED) {
            return;
        }
        if (in_array($this->state, [SharePointImportState::SUCCEEDED, SharePointImportState::FAILED], true)) {
            throw new DomainException('A terminal SharePoint import cannot be cancelled.');
        }
        $this->state = SharePointImportState::CANCELLED;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;
    }
    private function expectAndTransition(SharePointImportState $expected, SharePointImportState $next): void
    {
        if ($this->state !== $expected) {
            throw new DomainException('Invalid SharePoint import transition.');
        }
        $this->state = $next;
        $this->updatedAt = new DateTimeImmutable();
    }
}
