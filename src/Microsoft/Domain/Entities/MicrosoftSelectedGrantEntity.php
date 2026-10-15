<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SelectedGrantState;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_selected_grant')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_MS_SELECTED_GRANT',
    columns: ['tenant_connection_id', 'client_id', 'site_id'],
)]
final class MicrosoftSelectedGrantEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $connection;

    #[ORM\Column(name: 'client_id', type: Types::STRING, length: 36)]
    private string $clientId;

    #[ORM\Column(name: 'site_id', type: Types::STRING, length: 255)]
    private string $siteId;

    #[ORM\Column(type: Types::STRING, enumType: GraphAccessMode::class, length: 16)]
    private GraphAccessMode $mode;

    #[ORM\Column(name: 'required_role', type: Types::STRING, enumType: SelectedGrantRole::class, length: 16)]
    private SelectedGrantRole $requiredRole;

    #[ORM\Column(type: Types::STRING, enumType: SelectedGrantState::class, length: 16)]
    private SelectedGrantState $state = SelectedGrantState::PENDING;

    #[ORM\Column(name: 'observed_role', type: Types::STRING, length: 16, nullable: true)]
    private ?string $observedRole = null;

    #[ORM\Column(name: 'last_checked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftClientId $clientId,
        string $siteId,
        GraphAccessMode $mode,
        SelectedGrantRole $requiredRole,
    ) {
        if (!$connection->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new DomainException('Selected grant ownership is inconsistent.');
        }
        if ($siteId === '' || strlen($siteId) > 255 || preg_match('/[\x00-\x1f]/', $siteId) === 1) {
            throw new DomainException('Invalid Microsoft site identifier.');
        }
        if ($mode === GraphAccessMode::SERVICE && $requiredRole !== SelectedGrantRole::READ) {
            throw new DomainException('The Service application is read-only by architecture.');
        }
        $expectedClient = $mode === GraphAccessMode::DELEGATED
            ? $connection->getDelegatedClientId()
            : $connection->getServiceClientId();
        if ($expectedClient === null || !$expectedClient->equals($clientId)) {
            throw new DomainException('Selected grant application does not match its access mode.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->connection = $connection;
        $this->clientId = $clientId->value;
        $this->siteId = $siteId;
        $this->mode = $mode;
        $this->requiredRole = $requiredRole;
        $this->createdAt = new DateTimeImmutable();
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

    public function getClientId(): MicrosoftClientId
    {
        return new MicrosoftClientId($this->clientId);
    }

    public function getSiteId(): string
    {
        return $this->siteId;
    }

    public function getMode(): GraphAccessMode
    {
        return $this->mode;
    }

    public function getRequiredRole(): SelectedGrantRole
    {
        return $this->requiredRole;
    }

    public function getState(): SelectedGrantState
    {
        return $this->state;
    }

    public function getObservedRole(): ?SelectedGrantRole
    {
        return $this->observedRole === null ? null : SelectedGrantRole::from($this->observedRole);
    }

    public function getLastCheckedAt(): ?DateTimeImmutable
    {
        return $this->lastCheckedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function recordProbe(?SelectedGrantRole $observedRole): void
    {
        if ($this->state === SelectedGrantState::REVOKED) {
            return;
        }
        $this->observedRole = $observedRole?->value;
        $this->lastCheckedAt = new DateTimeImmutable();
        $this->state = $observedRole === $this->requiredRole
            ? SelectedGrantState::VERIFIED
            : SelectedGrantState::PENDING;
    }

    /**
     * Moves a delegated site grant into the production write workflow.
     *
     * This only changes Avatawork's local expectation. The permission must
     * still be proven against Microsoft Graph before it becomes verified.
     */
    public function requireDelegatedWrite(): void
    {
        if ($this->mode !== GraphAccessMode::DELEGATED) {
            throw new DomainException('Only a delegated Selected grant can be promoted to write.');
        }
        if ($this->state === SelectedGrantState::REVOKED) {
            throw new DomainException('A revoked Selected grant cannot be promoted.');
        }
        if ($this->requiredRole === SelectedGrantRole::WRITE) {
            return;
        }

        $this->requiredRole = SelectedGrantRole::WRITE;
        $this->observedRole = null;
        $this->lastCheckedAt = null;
        $this->state = SelectedGrantState::PENDING;
    }

    /** Restrict a delegated grant to reading; require a fresh Microsoft probe. */
    public function requireDelegatedRead(): void
    {
        if ($this->mode !== GraphAccessMode::DELEGATED || $this->state === SelectedGrantState::REVOKED) {
            throw new DomainException('Only an active delegated grant can be restricted to read.');
        }
        if ($this->requiredRole === SelectedGrantRole::READ) {
            return;
        }
        $this->requiredRole = SelectedGrantRole::READ;
        $this->observedRole = null;
        $this->lastCheckedAt = null;
        $this->state = SelectedGrantState::PENDING;
    }

    public function revoke(): void
    {
        $this->state = SelectedGrantState::REVOKED;
        $this->observedRole = null;
        $this->lastCheckedAt = new DateTimeImmutable();
    }
}
