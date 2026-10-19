<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_source_scope')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_SOURCE_BINDING', columns: ['binding_id'])]
final class SharePointSourceScopeEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $connection;
    #[ORM\OneToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointBindingEntity $binding;
    #[ORM\Column(name: 'display_name', type: Types::STRING, length: 255)] private string $displayName;
    #[ORM\Column(type: Types::STRING, enumType: SharePointSourceState::class, length: 24)]
    private SharePointSourceState $state;
    #[ORM\Column(name: 'sync_cursor', type: Types::TEXT, nullable: true)] private ?string $syncCursor = null;
    #[ORM\Column(name: 'last_synced_at', type: Types::DATETIME_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $lastSyncedAt = null;
    #[ORM\Column(name: 'error_code', type: Types::STRING, length: 64, nullable: true)] private ?string $errorCode = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(SharePointBindingEntity $binding, string $displayName)
    {
        $connection = $binding->getSite()->getConnection();
        if (!$connection->isActive() || trim($displayName) === '') {
            throw new DomainException('Invalid SharePoint source.');
        }
        $this->id = new Id();
        $this->workspace = $binding->getWorkspace();
        $this->connection = $connection;
        $this->binding = $binding;
        $this->displayName = mb_substr(trim($displayName), 0, 255);
        $this->state = SharePointSourceState::PREPARING;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Id { return $this->id; }
    public function getWorkspace(): WorkspaceEntity { return $this->workspace; }
    public function getConnection(): MicrosoftTenantConnectionEntity { return $this->connection; }
    public function getBinding(): SharePointBindingEntity { return $this->binding; }
    public function getDisplayName(): string { return $this->displayName; }
    public function getState(): SharePointSourceState { return $this->state; }
    public function getSyncCursor(): ?string { return $this->syncCursor; }
    public function getLastSyncedAt(): ?DateTimeImmutable { return $this->lastSyncedAt; }
    public function getErrorCode(): ?string { return $this->errorCode; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->updatedAt; }

    public function rename(string $displayName): void
    {
        if (trim($displayName) === '') { throw new DomainException('A source name is required.'); }
        $this->displayName = mb_substr(trim($displayName), 0, 255);
        $this->touch();
    }
    public function markAvailable(?string $cursor = null): void
    {
        $this->state = SharePointSourceState::AVAILABLE;
        $this->syncCursor = $cursor;
        $this->lastSyncedAt = new DateTimeImmutable();
        $this->errorCode = null;
        $this->updatedAt = $this->lastSyncedAt;
    }
    public function markPreparing(?string $cursor = null): void
    {
        $this->state = SharePointSourceState::PREPARING;
        $this->syncCursor = $cursor;
        $this->errorCode = null;
        $this->touch();
    }
    public function markActionRequired(string $safeCode): void { $this->fail(SharePointSourceState::ACTION_REQUIRED, $safeCode); }
    public function markInterrupted(string $safeCode): void { $this->fail(SharePointSourceState::INTERRUPTED, $safeCode); }
    public function suspend(): void { $this->state = SharePointSourceState::SUSPENDED; $this->touch(); }
    public function resume(): void { $this->markPreparing(null); }

    private function fail(SharePointSourceState $state, string $safeCode): void
    {
        if (preg_match('/^[A-Z0-9_]{3,64}$/', $safeCode) !== 1) { throw new DomainException('Unsafe source error code.'); }
        $this->state = $state;
        $this->errorCode = $safeCode;
        $this->touch();
    }
    private function touch(): void { $this->updatedAt = new DateTimeImmutable(); }
}
