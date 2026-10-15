<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftGroupRoleBindingEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class MicrosoftGroupRoleBindingRepository implements MicrosoftGroupRoleBindingRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(MicrosoftGroupRoleBindingEntity $binding): void
    {
        $this->em->persist($binding);
    }

    public function forWorkspaceConnection(Id $workspaceId, MicrosoftTenantConnectionEntity $connection): iterable
    {
        return $this->em->getRepository(MicrosoftGroupRoleBindingEntity::class)->findBy([
            'workspace' => $workspaceId,
            'tenantConnection' => $connection,
        ]);
    }

    public function findForWorkspaceConnectionAndGroup(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        \Microsoft\Domain\ValueObjects\MicrosoftObjectId $groupId,
    ): ?MicrosoftGroupRoleBindingEntity {
        return $this->em->getRepository(MicrosoftGroupRoleBindingEntity::class)
            ->findOneBy([
                'workspace' => $workspaceId,
                'tenantConnection' => $connection,
                'groupObjectId' => $groupId->value,
            ]);
    }

    public function remove(MicrosoftGroupRoleBindingEntity $binding): void
    {
        $this->em->remove($binding);
    }
}
