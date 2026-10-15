<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\MicrosoftConnectionState;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_tenant_connection')]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_TENANT_WORKSPACE', columns: ['workspace_id', 'tenant_id'])]
class MicrosoftTenantConnectionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(name: 'tenant_id', type: Types::STRING, length: 36)]
    private string $tenantId;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $issuer;

    #[ORM\Column(type: Types::STRING, enumType: MicrosoftConnectionState::class, length: 16)]
    private MicrosoftConnectionState $state;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $authzVersion = 1;

    #[ORM\Column(name: 'consent_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $consentVersion = 1;

    #[ORM\Column(name: 'configuration_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $configurationVersion = 1;

    #[ORM\Column(name: 'delegated_client_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $delegatedClientId = null;

    #[ORM\Column(name: 'service_client_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $serviceClientId = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(WorkspaceEntity $workspace, MicrosoftTenantId $tenantId)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->tenantId = $tenantId->value;
        $this->issuer = self::issuerFor($tenantId);
        $this->state = MicrosoftConnectionState::PENDING;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public static function issuerFor(MicrosoftTenantId $tenantId): string
    {
        return 'https://login.microsoftonline.com/' . $tenantId->value . '/v2.0';
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getTenantId(): MicrosoftTenantId
    {
        return new MicrosoftTenantId($this->tenantId);
    }

    public function getIssuer(): string
    {
        return $this->issuer;
    }

    public function getState(): MicrosoftConnectionState
    {
        return $this->state;
    }

    public function getAuthzVersion(): int
    {
        return $this->authzVersion;
    }

    public function getConfigurationVersion(): int
    {
        return $this->configurationVersion;
    }

    public function getConsentVersion(): int
    {
        return $this->consentVersion;
    }

    public function getDelegatedClientId(): ?MicrosoftClientId
    {
        return $this->delegatedClientId === null ? null : new MicrosoftClientId($this->delegatedClientId);
    }

    public function getServiceClientId(): ?MicrosoftClientId
    {
        return $this->serviceClientId === null ? null : new MicrosoftClientId($this->serviceClientId);
    }

    public function configureGraphApplications(
        MicrosoftClientId $ssoClientId,
        MicrosoftClientId $delegatedClientId,
        MicrosoftClientId $serviceClientId,
    ): void {
        if (
            $ssoClientId->equals($delegatedClientId)
            || $ssoClientId->equals($serviceClientId)
            || $delegatedClientId->equals($serviceClientId)
        ) {
            throw new DomainException('Microsoft SSO, Delegated and Service applications must be distinct.');
        }

        $changed = $this->delegatedClientId !== $delegatedClientId->value
            || $this->serviceClientId !== $serviceClientId->value;
        $this->delegatedClientId = $delegatedClientId->value;
        $this->serviceClientId = $serviceClientId->value;
        if ($changed) {
            $this->configurationVersion++;
            $this->authzVersion++;
            $this->touch();
        }
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function activate(): void
    {
        if ($this->state === MicrosoftConnectionState::REVOKED) {
            throw new DomainException('A revoked Microsoft tenant connection cannot be activated.');
        }
        $this->state = MicrosoftConnectionState::ACTIVE;
        $this->touch();
    }

    public function suspend(): void
    {
        if ($this->state === MicrosoftConnectionState::REVOKED) {
            return;
        }
        $this->state = MicrosoftConnectionState::SUSPENDED;
        $this->authzVersion++;
        $this->touch();
    }

    public function revoke(): void
    {
        if ($this->state !== MicrosoftConnectionState::REVOKED) {
            $this->state = MicrosoftConnectionState::REVOKED;
            $this->authzVersion++;
            $this->consentVersion++;
            $this->touch();
        }
    }

    public function isActive(): bool
    {
        return $this->state === MicrosoftConnectionState::ACTIVE;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
