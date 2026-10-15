<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Microsoft\Domain\ValueObjects\MicrosoftIdentityState;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_workspace_identity')]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_IDENTITY_CONNECTION_OBJECT', columns: ['tenant_connection_id', 'object_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_IDENTITY_WORKSPACE_USER', columns: ['workspace_id', 'user_id'])]
final class MicrosoftWorkspaceIdentityEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $tenantConnection;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'object_id', type: Types::STRING, length: 36)]
    private string $objectId;

    #[ORM\Column(type: Types::STRING, enumType: MicrosoftIdentityState::class, length: 16)]
    private MicrosoftIdentityState $state;

    #[ORM\Column(name: 'authz_version', type: Types::INTEGER, options: ['default' => 1])]
    private int $authzVersion = 1;

    #[ORM\Column(name: 'display_name', type: Types::STRING, length: 255, nullable: true)]
    private ?string $displayName;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $tenantConnection,
        UserEntity $user,
        MicrosoftObjectId $objectId,
        ?string $displayName = null,
    ) {
        if (!$tenantConnection->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Microsoft identity and connection must share a workspace.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->tenantConnection = $tenantConnection;
        $this->user = $user;
        $this->objectId = $objectId->value;
        $this->state = MicrosoftIdentityState::ACTIVE;
        $this->displayName = self::boundedDisplayName($displayName);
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

    public function getTenantConnection(): MicrosoftTenantConnectionEntity
    {
        return $this->tenantConnection;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getObjectId(): MicrosoftObjectId
    {
        return new MicrosoftObjectId($this->objectId);
    }

    public function getState(): MicrosoftIdentityState
    {
        return $this->state;
    }

    public function getAuthzVersion(): int
    {
        return $this->authzVersion;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function isActive(): bool
    {
        return $this->state === MicrosoftIdentityState::ACTIVE;
    }

    public function suspend(): void
    {
        if ($this->state !== MicrosoftIdentityState::REVOKED) {
            $this->state = MicrosoftIdentityState::SUSPENDED;
            $this->authzVersion++;
            $this->updatedAt = new DateTimeImmutable();
        }
    }

    public function revoke(): void
    {
        if ($this->state !== MicrosoftIdentityState::REVOKED) {
            $this->state = MicrosoftIdentityState::REVOKED;
            $this->authzVersion++;
            $this->user->revokeSessions();
            $this->updatedAt = new DateTimeImmutable();
        }
    }

    public function reactivate(): void
    {
        $this->state = MicrosoftIdentityState::ACTIVE;
        $this->authzVersion++;
        $this->user->revokeSessions();
        $this->updatedAt = new DateTimeImmutable();
    }

    private static function boundedDisplayName(?string $displayName): ?string
    {
        $displayName = $displayName === null ? null : trim($displayName);
        return $displayName === null || $displayName === ''
            ? null
            : mb_substr($displayName, 0, 255);
    }
}
