<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_site_connection')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_SITE_WORKSPACE', columns: ['workspace_id', 'site_id'])]
class SharePointSiteConnectionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $connection;
    #[ORM\Column(name: 'site_id', type: Types::STRING, length: 255)] private string $siteId;
    #[ORM\Column(name: 'web_url', type: Types::STRING, length: 2048)] private string $webUrl;
    #[ORM\Column(type: Types::STRING, length: 255)] private string $hostname;
    #[ORM\Column(type: Types::STRING, enumType: SharePointResourceState::class, length: 16)]
    private SharePointResourceState $state = SharePointResourceState::PENDING;
    #[ORM\Column(name: 'delegated_role', type: Types::STRING, length: 16, nullable: true)]
    private ?string $delegatedRole = null;
    #[ORM\Column(name: 'service_role', type: Types::STRING, length: 16, nullable: true)]
    private ?string $serviceRole = null;
    #[ORM\Column(name: 'health_reason', type: Types::STRING, length: 64, nullable: true)]
    private ?string $healthReason = null;
    #[ORM\Column(type: Types::INTEGER)] private int $version = 1;
    #[ORM\Column(name: 'last_verified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastVerifiedAt = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;
    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        string $siteId,
        string $webUrl,
        SharePointUrlPolicy $urls,
    ) {
        if (!$connection->getWorkspace()->getId()->equals($workspace->getId()) || $siteId === '' || strlen($siteId) > 255) {
            throw new DomainException('SharePoint site ownership is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->connection = $connection;
        $this->siteId = $siteId;
        $this->webUrl = $urls->canonicalize($webUrl);
        $this->hostname = $urls->hostname($this->webUrl);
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
    public function getConnection(): MicrosoftTenantConnectionEntity
    {
        return $this->connection;
    }
    public function getSiteId(): string
    {
        return $this->siteId;
    }
    public function getWebUrl(): string
    {
        return $this->webUrl;
    }
    public function getHostname(): string
    {
        return $this->hostname;
    }
    public function getState(): SharePointResourceState
    {
        return $this->state;
    }
    public function getDelegatedRole(): ?SelectedGrantRole
    {
        return $this->delegatedRole === null ? null : SelectedGrantRole::from($this->delegatedRole);
    }
    public function getServiceRole(): ?SelectedGrantRole
    {
        return $this->serviceRole === null ? null : SelectedGrantRole::from($this->serviceRole);
    }
    public function getHealthReason(): ?string
    {
        return $this->healthReason;
    }
    public function getLastVerifiedAt(): ?DateTimeImmutable
    {
        return $this->lastVerifiedAt;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function verify(SelectedGrantRole $delegated, SelectedGrantRole $service): void
    {
        if (!in_array($delegated, [SelectedGrantRole::READ, SelectedGrantRole::WRITE], true) || $service !== SelectedGrantRole::READ) {
            $this->markStale('selected_role_insufficient');
            throw new DomainException('SharePoint Selected roles are insufficient.');
        }
        $this->delegatedRole = $delegated->value;
        $this->serviceRole = $service->value;
        $this->state = SharePointResourceState::ACTIVE;
        $this->healthReason = null;
        $this->lastVerifiedAt = new DateTimeImmutable();
        $this->touch();
    }

    public function markStale(string $reason): void
    {
        $this->state = SharePointResourceState::STALE;
        $this->healthReason = preg_match('/^[a-z0-9_]{1,64}$/', $reason) === 1 ? $reason : 'unknown';
        $this->touch();
    }

    public function revoke(): void
    {
        $this->state = SharePointResourceState::REVOKED;
        $this->touch();
    }

    public function suspend(string $reason = 'operator_suspended'): void
    {
        if ($this->state === SharePointResourceState::REVOKED) {
            throw new DomainException('A revoked SharePoint site cannot be suspended.');
        }
        $this->markStale($reason);
    }
    public function isActive(): bool
    {
        return $this->state === SharePointResourceState::ACTIVE;
    }
    private function touch(): void
    {
        $this->version++;
        $this->updatedAt = new DateTimeImmutable();
    }
}
