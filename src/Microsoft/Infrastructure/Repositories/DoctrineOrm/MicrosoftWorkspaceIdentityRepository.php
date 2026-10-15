<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

final class MicrosoftWorkspaceIdentityRepository implements MicrosoftWorkspaceIdentityRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(MicrosoftWorkspaceIdentityEntity $identity): void
    {
        $this->em->persist($identity);
    }

    public function findForWorkspaceConnectionAndObject(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftObjectId $objectId,
    ): ?MicrosoftWorkspaceIdentityEntity {
        return $this->em->getRepository(MicrosoftWorkspaceIdentityEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'tenantConnection' => $connection,
            'objectId' => $objectId->value,
        ]);
    }

    public function findForWorkspaceAndId(Id $workspaceId, Id $identityId): ?MicrosoftWorkspaceIdentityEntity
    {
        return $this->em->getRepository(MicrosoftWorkspaceIdentityEntity::class)->findOneBy([
            'id.value' => $identityId,
            'workspace' => $workspaceId,
        ]);
    }

    public function findForWorkspaceConnectionAndUser(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        UserEntity $user,
    ): ?MicrosoftWorkspaceIdentityEntity {
        return $this->em->getRepository(MicrosoftWorkspaceIdentityEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'tenantConnection' => $connection,
            'user' => $user,
        ]);
    }
    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
    {
        $identities = $this->em->getRepository(MicrosoftWorkspaceIdentityEntity::class)->findBy([
            'workspace' => $workspaceId,
            'tenantConnection' => $connectionId,
        ]);

        return array_values(array_filter(
            $identities,
            static fn(MicrosoftWorkspaceIdentityEntity $identity): bool =>
                $identity->getUser()->getErasedAt() === null,
        ));
    }
}
