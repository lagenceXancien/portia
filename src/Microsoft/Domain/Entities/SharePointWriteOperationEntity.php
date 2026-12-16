<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\SharePointWriteAction;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_write_operation')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_WRITE_IDEMPOTENCY', columns: ['workspace_id', 'idempotency_key'])]
final class SharePointWriteOperationEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: true, onDelete: 'CASCADE')]
    private ?SharePointBindingEntity $binding;
    /** The library written to: the binding's, or the one chosen in « Ranger dans SharePoint » (24/11). */
    #[ORM\ManyToOne(targetEntity: SharePointDriveSelectionEntity::class)]
    #[ORM\JoinColumn(name: 'drive_selection_id', nullable: true, onDelete: 'CASCADE')]
    private ?SharePointDriveSelectionEntity $drive;
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $actor;
    #[ORM\ManyToOne(targetEntity: FileUnitEntity::class)]
    #[ORM\JoinColumn(name: 'source_unit_id', nullable: true, onDelete: 'SET NULL')]
    private ?FileUnitEntity $sourceUnit;
    #[ORM\Column(type: Types::STRING, enumType: SharePointWriteAction::class, length: 24)]
    private SharePointWriteAction $action;
    #[ORM\Column(type: Types::STRING, enumType: SharePointWriteState::class, length: 24)]
    private SharePointWriteState $state = SharePointWriteState::PENDING;
    #[ORM\Column(name: 'parent_item_id', type: Types::STRING, length: 255)] private string $parentItemId;
    #[ORM\Column(name: 'target_name', type: Types::STRING, length: 255)] private string $targetName;
    #[ORM\Column(name: 'source_hash', type: Types::STRING, length: 64, nullable: true)] private ?string $sourceHash;
    #[ORM\Column(name: 'source_mime', type: Types::STRING, length: 127, nullable: true)] private ?string $sourceMime;
    #[ORM\Column(name: 'source_size', type: Types::BIGINT)] private int $sourceSize;
    #[ORM\Column(name: 'idempotency_key', type: Types::STRING, length: 128)] private string $idempotencyKey;
    #[ORM\Column(name: 'result_item_id', type: Types::STRING, length: 255, nullable: true)] private ?string $resultItemId = null;
    #[ORM\Column(name: 'result_etag', type: Types::STRING, length: 255, nullable: true)] private ?string $resultEtag = null;
    #[ORM\Column(name: 'result_web_url', type: Types::STRING, length: 2048, nullable: true)] private ?string $resultWebUrl = null;
    #[ORM\Column(name: 'uploaded_bytes', type: Types::BIGINT)] private int $uploadedBytes = 0;
    #[ORM\Column(name: 'chunk_count', type: Types::INTEGER)] private int $chunkCount = 0;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)] private ?string $errorCode = null;
    #[ORM\Column(name: 'upload_session_ciphertext', type: Types::TEXT, nullable: true)] private ?string $uploadSessionCiphertext = null;
    #[ORM\Column(name: 'upload_session_nonce', type: Types::STRING, length: 64, nullable: true)] private ?string $uploadSessionNonce = null;
    #[ORM\Column(name: 'upload_session_wrapped_key', type: Types::TEXT, nullable: true)] private ?string $uploadSessionWrappedKey = null;
    #[ORM\Column(name: 'upload_session_key_nonce', type: Types::STRING, length: 64, nullable: true)] private ?string $uploadSessionKeyNonce = null;
    #[ORM\Column(name: 'upload_session_key_version', type: Types::STRING, length: 64, nullable: true)] private ?string $uploadSessionKeyVersion = null;
    #[ORM\Column(name: 'upload_session_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $uploadSessionExpiresAt = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;
    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $completedAt = null;

    public function __construct(
        SharePointBindingEntity|SharePointWriteTarget $target,
        UserEntity $actor,
        SharePointWriteAction $action,
        string $parentItemId,
        string $targetName,
        string $idempotencyKey,
        ?FileUnitEntity $sourceUnit = null,
        ?string $sourceHash = null,
        ?string $sourceMime = null,
        int $sourceSize = 0,
    ) {
        if (
            $parentItemId === '' || $targetName === ''
            || preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey) !== 1
            || ($sourceHash !== null && preg_match('/^[a-f0-9]{64}$/', $sourceHash) !== 1)
            || $sourceSize < 0
        ) {
            throw new DomainException('Invalid SharePoint write operation.');
        }
        $target = $target instanceof SharePointBindingEntity ? SharePointWriteTarget::ofBinding($target) : $target;
        // An upload comes from a file unit of the workspace, or, for « Ranger dans
        // SharePoint » (lot 6), from bytes the service hashed itself.
        $foreignUnit = $sourceUnit !== null
            && !$sourceUnit->getWorkspace()?->getId()->equals($target->workspace->getId());
        $noSource = $sourceUnit === null && $sourceHash === null;
        if ($action === SharePointWriteAction::UPLOAD_FILE && ($foreignUnit || $noSource)) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
        $this->id = new Id();
        $this->workspace = $target->workspace;
        $this->binding = $target->binding;
        $this->drive = $target->drive;
        $this->actor = $actor;
        $this->action = $action;
        $this->parentItemId = $parentItemId;
        $this->targetName = mb_substr($targetName, 0, 255);
        $this->idempotencyKey = $idempotencyKey;
        $this->sourceUnit = $sourceUnit;
        $this->sourceHash = $sourceHash;
        $this->sourceMime = $sourceMime;
        $this->sourceSize = $sourceSize;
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
    /** Null when the write went to a folder chosen in a library, outside any binding. */
    public function getBinding(): ?SharePointBindingEntity
    {
        return $this->binding;
    }

    public function getDrive(): SharePointDriveSelectionEntity
    {
        // Rows written before 24/11 only carry the binding.
        return $this->drive ?? $this->binding?->getDrive()
            ?? throw new DomainException('SharePoint write operation has no library.');
    }

    public function getSite(): SharePointSiteConnectionEntity
    {
        return $this->getDrive()->getSite();
    }
    public function getActor(): ?UserEntity
    {
        return $this->actor;
    }
    public function getSourceUnit(): ?FileUnitEntity
    {
        return $this->sourceUnit;
    }
    public function getAction(): SharePointWriteAction
    {
        return $this->action;
    }
    public function getState(): SharePointWriteState
    {
        return $this->state;
    }
    public function getParentItemId(): string
    {
        return $this->parentItemId;
    }
    public function getTargetName(): string
    {
        return $this->targetName;
    }
    public function getSourceHash(): ?string
    {
        return $this->sourceHash;
    }
    public function getSourceMime(): ?string
    {
        return $this->sourceMime;
    }
    public function getSourceSize(): int
    {
        return $this->sourceSize;
    }
    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }
    public function getResultItemId(): ?string
    {
        return $this->resultItemId;
    }
    public function getResultEtag(): ?string
    {
        return $this->resultEtag;
    }
    public function getResultWebUrl(): ?string
    {
        return $this->resultWebUrl;
    }
    public function getUploadedBytes(): int
    {
        return $this->uploadedBytes;
    }
    public function getChunkCount(): int
    {
        return $this->chunkCount;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
    /** @return array{ciphertext:string,nonce:string,wrapped_key:string,key_nonce:string,key_version:string,expires_at:DateTimeImmutable}|null */
    public function encryptedUploadSession(): ?array
    {
        if (
            $this->uploadSessionCiphertext === null || $this->uploadSessionNonce === null
            || $this->uploadSessionWrappedKey === null || $this->uploadSessionKeyNonce === null
            || $this->uploadSessionKeyVersion === null || $this->uploadSessionExpiresAt === null
        ) {
            return null;
        }
        return [
            'ciphertext' => $this->uploadSessionCiphertext,
            'nonce' => $this->uploadSessionNonce,
            'wrapped_key' => $this->uploadSessionWrappedKey,
            'key_nonce' => $this->uploadSessionKeyNonce,
            'key_version' => $this->uploadSessionKeyVersion,
            'expires_at' => $this->uploadSessionExpiresAt,
        ];
    }
    /** @param array{ciphertext:string,nonce:string,wrapped_key:string,key_nonce:string,key_version:string} $payload */
    public function storeUploadSession(array $payload, DateTimeImmutable $expiresAt): void
    {
        if ($this->action !== SharePointWriteAction::UPLOAD_FILE || $this->state !== SharePointWriteState::RUNNING) {
            throw new DomainException('An upload session cannot be attached to this operation.');
        }
        $this->uploadSessionCiphertext = $payload['ciphertext'];
        $this->uploadSessionNonce = $payload['nonce'];
        $this->uploadSessionWrappedKey = $payload['wrapped_key'];
        $this->uploadSessionKeyNonce = $payload['key_nonce'];
        $this->uploadSessionKeyVersion = $payload['key_version'];
        $this->uploadSessionExpiresAt = $expiresAt;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function destroyUploadSession(): void
    {
        $this->uploadSessionCiphertext = null;
        $this->uploadSessionNonce = null;
        $this->uploadSessionWrappedKey = null;
        $this->uploadSessionKeyNonce = null;
        $this->uploadSessionKeyVersion = null;
        $this->uploadSessionExpiresAt = null;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function matches(
        SharePointWriteTarget $target,
        SharePointWriteAction $action,
        string $parentItemId,
        string $targetName,
        ?string $sourceHash,
    ): bool {
        $key = $this->binding !== null ? (string) $this->binding->getId() : 'drive:' . (string) $this->getDrive()->getId();

        return $key === $target->key()
            && $this->action === $action
            && hash_equals($this->parentItemId, $parentItemId)
            && hash_equals($this->targetName, $targetName)
            && $this->sourceHash === $sourceHash;
    }

    public function authorize(): void
    {
        $this->transition(SharePointWriteState::PENDING, SharePointWriteState::AUTHORIZED);
    }
    public function start(): void
    {
        $this->transition(SharePointWriteState::AUTHORIZED, SharePointWriteState::RUNNING);
    }
    public function recordChunk(int $bytes): void
    {
        if ($this->state !== SharePointWriteState::RUNNING || $bytes < 1) {
            throw new DomainException('Invalid SharePoint upload progress.');
        }
        $this->uploadedBytes += $bytes;
        $this->chunkCount++;
        $this->updatedAt = new DateTimeImmutable();
    }
    public function synchronizeUploadedBytes(int $bytes): void
    {
        if ($this->state !== SharePointWriteState::RUNNING || $bytes < 0 || $bytes > $this->sourceSize) {
            throw new DomainException('Invalid SharePoint upload offset.');
        }
        if ($bytes > $this->uploadedBytes) {
            $this->chunkCount++;
        }
        $this->uploadedBytes = $bytes;
        $this->updatedAt = new DateTimeImmutable();
    }
    /** @param array{id:string,etag:?string,web_url:string} $result */
    public function succeed(array $result): void
    {
        if ($this->state !== SharePointWriteState::RUNNING || $result['id'] === '' || $result['web_url'] === '') {
            throw new DomainException('Invalid SharePoint write result.');
        }
        $this->resultItemId = $result['id'];
        $this->resultEtag = $result['etag'];
        $this->resultWebUrl = $result['web_url'];
        $this->finish(SharePointWriteState::SUCCEEDED, null);
    }
    public function conflict(): void
    {
        $this->finish(SharePointWriteState::CONFLICT, 'SHAREPOINT_NAME_CONFLICT');
    }
    public function fail(string $code = 'SHAREPOINT_WRITE_FAILED'): void
    {
        $this->finish(SharePointWriteState::FAILED, $code);
    }
    public function unknown(): void
    {
        $this->finish(SharePointWriteState::UNKNOWN_OUTCOME, 'UNKNOWN_OUTCOME');
    }
    public function cancel(): void
    {
        if ($this->state === SharePointWriteState::CANCELLED) {
            return;
        }
        if (
            !in_array($this->state, [
            SharePointWriteState::PENDING,
            SharePointWriteState::AUTHORIZED,
            SharePointWriteState::RUNNING,
            ], true)
        ) {
            throw new DomainException('A terminal SharePoint write cannot be cancelled.');
        }
        $this->state = SharePointWriteState::CANCELLED;
        $this->errorCode = null;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;
    }
    private function transition(SharePointWriteState $from, SharePointWriteState $to): void
    {
        if ($this->state !== $from) {
            throw new DomainException('Invalid SharePoint write transition.');
        }
        $this->state = $to;
        $this->updatedAt = new DateTimeImmutable();
    }
    private function finish(SharePointWriteState $state, ?string $code): void
    {
        if ($this->state !== SharePointWriteState::RUNNING) {
            throw new DomainException('Invalid SharePoint write terminal transition.');
        }
        $this->state = $state;
        $this->errorCode = $code;
        $this->completedAt = new DateTimeImmutable();
        $this->updatedAt = $this->completedAt;
    }
}
