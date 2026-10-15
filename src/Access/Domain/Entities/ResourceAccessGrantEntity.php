<?php

declare(strict_types=1);

namespace Access\Domain\Entities;

use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'resource_access_grant')]
#[ORM\Index(columns: ['workspace_id', 'resource_type', 'resource_id'], name: 'IDX_ACCESS_GRANT_RESOURCE')]
#[ORM\Index(columns: ['principal_type', 'principal_id'], name: 'IDX_ACCESS_GRANT_PRINCIPAL')]
#[ORM\Index(columns: ['origin_key'], name: 'IDX_ACCESS_GRANT_ORIGIN')]
#[ORM\UniqueConstraint(
    columns: ['workspace_id', 'resource_type', 'resource_id', 'principal_type', 'principal_id', 'origin_key'],
    name: 'UNIQ_ACCESS_GRANT_SOURCE'
)]
#[ORM\HasLifecycleCallbacks]
class ResourceAccessGrantEntity
{
    public const DIRECT_ORIGIN = 'direct';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: 48, enumType: ResourceType::class, name: 'resource_type')]
    private ResourceType $resourceType;

    #[ORM\Column(type: 'uuid_binary', name: 'resource_id')]
    private UuidInterface $resourceId;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: PrincipalType::class, name: 'principal_type')]
    private PrincipalType $principalType;

    #[ORM\Column(type: 'uuid_binary', name: 'principal_id')]
    private UuidInterface $principalId;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: AccessRole::class, name: 'role')]
    private AccessRole $role;

    #[ORM\Column(type: Types::STRING, length: 96, name: 'origin_key')]
    private string $originKey;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        WorkspaceEntity $workspace,
        ResourceType $resourceType,
        Id $resourceId,
        PrincipalType $principalType,
        Id $principalId,
        AccessRole $role,
        ?UserEntity $createdBy = null,
        string $originKey = self::DIRECT_ORIGIN,
    ) {
        $role = $role->asStoredGrant();
        if ($principalType === PrincipalType::WORKSPACE) {
            $role = $role->asWorkspaceGrant();
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->resourceType = $resourceType;
        $this->resourceId = $resourceId->getValue();
        $this->principalType = $principalType;
        $this->principalId = $principalId->getValue();
        $this->role = $role;
        $this->createdBy = $createdBy;
        $this->originKey = trim($originKey) ?: self::DIRECT_ORIGIN;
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

    public function getResourceType(): ResourceType
    {
        return $this->resourceType;
    }

    public function getResourceId(): Id
    {
        return new Id($this->resourceId->toString());
    }

    public function getPrincipalType(): PrincipalType
    {
        return $this->principalType;
    }

    public function getPrincipalId(): Id
    {
        return new Id($this->principalId->toString());
    }

    public function getRole(): AccessRole
    {
        return $this->role;
    }

    public function setRole(AccessRole $role): self
    {
        $role = $role->asStoredGrant();
        $this->role = $this->principalType === PrincipalType::WORKSPACE
            ? $role->asWorkspaceGrant()
            : $role;

        return $this;
    }

    public function getOriginKey(): string
    {
        return $this->originKey;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
