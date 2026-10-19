<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_group_role_binding')]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_GROUP_WORKSPACE_OBJECT', columns: ['workspace_id', 'group_object_id'])]
final class MicrosoftGroupRoleBindingEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: MicrosoftTenantConnectionEntity::class)]
    #[ORM\JoinColumn(name: 'tenant_connection_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private MicrosoftTenantConnectionEntity $tenantConnection;

    #[ORM\Column(name: 'group_object_id', type: Types::STRING, length: 36)]
    private string $groupObjectId;

    #[ORM\Column(type: Types::STRING, enumType: WorkspaceMembershipRole::class, length: 16)]
    private WorkspaceMembershipRole $role;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        MicrosoftTenantConnectionEntity $tenantConnection,
        MicrosoftObjectId $groupObjectId,
        WorkspaceMembershipRole $role,
    ) {
        if (!$tenantConnection->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Group binding and connection must share a workspace.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->tenantConnection = $tenantConnection;
        $this->groupObjectId = $groupObjectId->value;
        $this->role = $role;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getTenantConnection(): MicrosoftTenantConnectionEntity
    {
        return $this->tenantConnection;
    }

    public function getGroupObjectId(): MicrosoftObjectId
    {
        return new MicrosoftObjectId($this->groupObjectId);
    }

    public function getRole(): WorkspaceMembershipRole
    {
        return $this->role;
    }

    public function changeRole(WorkspaceMembershipRole $role): void
    {
        $this->role = $role;
    }
}
