<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\EnterpriseOnboardingChannel;
use Microsoft\Domain\ValueObjects\EnterpriseOnboardingState;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_enterprise_onboarding')]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_ONBOARDING_WORKSPACE_TENANT', columns: ['workspace_id', 'expected_tenant_id'])]
final class EnterpriseOnboardingDraftEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'started_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private UserEntity $startedBy;

    #[ORM\Column(name: 'expected_tenant_id', type: Types::STRING, length: 36)]
    private string $expectedTenantId;

    #[ORM\Column(name: 'verified_admin_object_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $verifiedAdminObjectId = null;

    #[ORM\Column(type: Types::STRING, enumType: EnterpriseOnboardingChannel::class, length: 16)]
    private EnterpriseOnboardingChannel $channel;

    #[ORM\Column(type: Types::STRING, enumType: EnterpriseOnboardingState::class, length: 16)]
    private EnterpriseOnboardingState $state;

    #[ORM\Version]
    #[ORM\Column(name: 'lock_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $lockVersion = 1;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiresAt;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $startedBy,
        MicrosoftTenantId $expectedTenantId,
        EnterpriseOnboardingChannel $channel,
        DateTimeImmutable $expiresAt,
    ) {
        if (!$workspace->hasUser($startedBy)) {
            throw new DomainException('The onboarding operator must belong to the workspace.');
        }

        $now = new DateTimeImmutable();
        if ($expiresAt <= $now) {
            throw new DomainException('The onboarding expiry must be in the future.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->startedBy = $startedBy;
        $this->expectedTenantId = $expectedTenantId->value;
        $this->channel = $channel;
        $this->state = EnterpriseOnboardingState::DRAFT;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getStartedBy(): UserEntity
    {
        return $this->startedBy;
    }
    public function getExpectedTenantId(): MicrosoftTenantId
    {
        return new MicrosoftTenantId($this->expectedTenantId);
    }
    public function getChannel(): EnterpriseOnboardingChannel
    {
        return $this->channel;
    }
    public function getState(): EnterpriseOnboardingState
    {
        return $this->state;
    }
    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
    public function getLockVersion(): int
    {
        return $this->lockVersion;
    }
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getVerifiedAdminObjectId(): ?MicrosoftObjectId
    {
        return $this->verifiedAdminObjectId === null
            ? null
            : new MicrosoftObjectId($this->verifiedAdminObjectId);
    }

    public function invite(): void
    {
        $this->transition(EnterpriseOnboardingState::DRAFT, EnterpriseOnboardingState::INVITED);
    }

    public function recordConsent(MicrosoftTenantId $tenantId): void
    {
        if (!$tenantId->equals($this->getExpectedTenantId())) {
            throw new DomainException('Admin consent tenant does not match the onboarding tenant.');
        }
        $this->transition(EnterpriseOnboardingState::INVITED, EnterpriseOnboardingState::CONSENTED);
    }

    public function verify(MicrosoftTenantId $tenantId, MicrosoftObjectId $adminObjectId): void
    {
        if (!$tenantId->equals($this->getExpectedTenantId())) {
            throw new DomainException('Authenticated tenant does not match the onboarding tenant.');
        }
        $this->transition(EnterpriseOnboardingState::CONSENTED, EnterpriseOnboardingState::VERIFIED);
        $this->verifiedAdminObjectId = $adminObjectId->value;
    }

    public function activate(): void
    {
        if ($this->verifiedAdminObjectId === null) {
            throw new DomainException('A fresh exact-tenant administrator authentication is required.');
        }
        $this->transition(EnterpriseOnboardingState::VERIFIED, EnterpriseOnboardingState::ACTIVE);
    }

    public function cancel(): void
    {
        if (in_array($this->state, [EnterpriseOnboardingState::ACTIVE, EnterpriseOnboardingState::EXPIRED], true)) {
            throw new DomainException('This onboarding cannot be cancelled.');
        }
        $this->state = EnterpriseOnboardingState::CANCELLED;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function retry(DateTimeImmutable $expiresAt): void
    {
        if (
            !in_array(
                $this->state,
                [EnterpriseOnboardingState::EXPIRED, EnterpriseOnboardingState::CANCELLED],
                true,
            )
        ) {
            throw new DomainException('Only expired or cancelled onboarding can be retried.');
        }
        if ($expiresAt <= new DateTimeImmutable()) {
            throw new DomainException('The onboarding expiry must be in the future.');
        }

        $this->state = EnterpriseOnboardingState::INVITED;
        $this->verifiedAdminObjectId = null;
        $this->expiresAt = $expiresAt;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function expire(DateTimeImmutable $now): void
    {
        if ($this->state !== EnterpriseOnboardingState::ACTIVE && $now >= $this->expiresAt) {
            $this->state = EnterpriseOnboardingState::EXPIRED;
            $this->updatedAt = $now;
        }
    }

    private function transition(
        EnterpriseOnboardingState $from,
        EnterpriseOnboardingState $to,
    ): void {
        if ($this->state !== $from || new DateTimeImmutable() >= $this->expiresAt) {
            throw new DomainException('Illegal or expired enterprise onboarding transition.');
        }
        $this->state = $to;
        $this->updatedAt = new DateTimeImmutable();
    }
}
