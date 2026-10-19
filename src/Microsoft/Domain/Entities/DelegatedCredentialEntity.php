<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\DelegatedCredentialState;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_delegated_credential')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_MS_DELEGATED_IDENTITY_APP',
    columns: ['tenant_connection_id', 'identity_id', 'client_id'],
)]
final class DelegatedCredentialEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $connection;

    #[ORM\ManyToOne(targetEntity: MicrosoftWorkspaceIdentityEntity::class)]
    #[ORM\JoinColumn(name: 'identity_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftWorkspaceIdentityEntity $identity;

    #[ORM\Column(name: 'client_id', type: Types::STRING, length: 36)]
    private string $clientId;

    #[ORM\Column(type: Types::STRING, enumType: DelegatedCredentialState::class, length: 24)]
    private DelegatedCredentialState $state;

    #[ORM\Column(name: 'credential_version', type: Types::INTEGER)]
    private int $credentialVersion = 1;

    #[ORM\Column(name: 'consent_version', type: Types::INTEGER)]
    private int $consentVersion;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER)]
    private int $authzVersion;

    #[ORM\Version]
    #[ORM\Column(name: 'lock_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $lockVersion = 1;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftWorkspaceIdentityEntity $identity,
        MicrosoftClientId $clientId,
    ) {
        if (
            !$connection->getWorkspace()->getId()->equals($workspace->getId())
            || !$identity->getWorkspace()->getId()->equals($workspace->getId())
            || !$identity->getTenantConnection()->getId()->equals($connection->getId())
        ) {
            throw new DomainException('Delegated credential ownership is inconsistent.');
        }
        $configuredClientId = $connection->getDelegatedClientId();
        if ($configuredClientId === null || !$clientId->equals($configuredClientId)) {
            throw new DomainException('Delegated credential application does not match the tenant connection.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->connection = $connection;
        $this->identity = $identity;
        $this->clientId = $clientId->value;
        $this->state = DelegatedCredentialState::ACTIVE;
        $this->consentVersion = $connection->getConsentVersion();
        $this->authzVersion = $connection->getAuthzVersion();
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

    public function getIdentity(): MicrosoftWorkspaceIdentityEntity
    {
        return $this->identity;
    }

    public function getClientId(): MicrosoftClientId
    {
        return new MicrosoftClientId($this->clientId);
    }

    public function getState(): DelegatedCredentialState
    {
        return $this->state;
    }

    public function getCredentialVersion(): int
    {
        return $this->credentialVersion;
    }

    public function getConsentVersion(): int
    {
        return $this->consentVersion;
    }

    public function getAuthzVersion(): int
    {
        return $this->authzVersion;
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getLockVersion(): int
    {
        return $this->lockVersion;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isUsable(): bool
    {
        return $this->state === DelegatedCredentialState::ACTIVE
            && $this->connection->isActive()
            && $this->consentVersion === $this->connection->getConsentVersion()
            && $this->authzVersion === $this->connection->getAuthzVersion();
    }

    public function recordRotation(?DateTimeImmutable $expiresAt = null): void
    {
        if ($this->state === DelegatedCredentialState::REVOKED) {
            throw new DomainException('A revoked delegated credential cannot be rotated.');
        }
        $this->credentialVersion++;
        $this->expiresAt = $expiresAt;
        $this->state = DelegatedCredentialState::ACTIVE;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function requireReauthentication(): void
    {
        if ($this->state !== DelegatedCredentialState::REVOKED) {
            $this->state = DelegatedCredentialState::REAUTH_REQUIRED;
            $this->credentialVersion++;
            $this->updatedAt = new DateTimeImmutable();
        }
    }

    public function revoke(): void
    {
        if ($this->state !== DelegatedCredentialState::REVOKED) {
            $this->state = DelegatedCredentialState::REVOKED;
            $this->credentialVersion++;
            $this->revokedAt = new DateTimeImmutable();
            $this->updatedAt = $this->revokedAt;
        }
    }

    public function reconnect(?DateTimeImmutable $expiresAt = null): void
    {
        $this->state = DelegatedCredentialState::ACTIVE;
        $this->revokedAt = null;
        $this->expiresAt = $expiresAt;
        $this->consentVersion = $this->connection->getConsentVersion();
        $this->authzVersion = $this->connection->getAuthzVersion();
        $this->credentialVersion++;
        $this->updatedAt = new DateTimeImmutable();
    }
}
