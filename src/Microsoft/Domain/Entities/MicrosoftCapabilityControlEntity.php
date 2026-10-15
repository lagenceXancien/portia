<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_capability_control')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_MS_CAPABILITY_SCOPE',
    columns: ['workspace_id', 'tenant_connection_id', 'capability'],
)]
final class MicrosoftCapabilityControlEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MicrosoftTenantConnectionEntity $connection;

    #[ORM\Column(name: 'tenant_id', type: Types::STRING, length: 36)]
    private string $tenantId;

    #[ORM\Column(type: Types::STRING, enumType: GraphCapability::class, length: 16)]
    private GraphCapability $capability;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $enabled;

    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantId $tenantId,
        GraphCapability $capability,
        bool $enabled,
        ?MicrosoftTenantConnectionEntity $connection = null,
    ) {
        if (
            $connection !== null && (
            !$connection->getWorkspace()->getId()->equals($workspace->getId())
            || !$connection->getTenantId()->equals($tenantId)
            )
        ) {
            throw new DomainException('Microsoft capability scope is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->connection = $connection;
        $this->tenantId = $tenantId->value;
        $this->capability = $capability;
        $this->enabled = $enabled;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getConnection(): ?MicrosoftTenantConnectionEntity
    {
        return $this->connection;
    }

    public function getTenantId(): MicrosoftTenantId
    {
        return new MicrosoftTenantId($this->tenantId);
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCapability(): GraphCapability
    {
        return $this->capability;
    }

    public function setEnabled(bool $enabled): void
    {
        if ($this->enabled !== $enabled) {
            $this->enabled = $enabled;
            $this->version++;
            $this->updatedAt = new DateTimeImmutable();
        }
    }
}
