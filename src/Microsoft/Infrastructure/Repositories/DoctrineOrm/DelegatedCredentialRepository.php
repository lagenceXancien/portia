<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Shared\Domain\ValueObjects\Id;

final class DelegatedCredentialRepository implements DelegatedCredentialRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(DelegatedCredentialEntity $credential): void
    {
        $this->entityManager->persist($credential);
    }

    public function findForWorkspaceAndId(Id $workspaceId, Id $credentialId): ?DelegatedCredentialEntity
    {
        return $this->entityManager->getRepository(DelegatedCredentialEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'id.value' => $credentialId,
        ]);
    }

    public function findForWorkspaceIdentityAndApplication(
        Id $workspaceId,
        MicrosoftTenantConnectionEntity $connection,
        MicrosoftWorkspaceIdentityEntity $identity,
        MicrosoftClientId $clientId,
    ): ?DelegatedCredentialEntity {
        return $this->entityManager->getRepository(DelegatedCredentialEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'connection' => $connection,
            'identity' => $identity,
            'clientId' => $clientId->value,
        ]);
    }

    public function listForWorkspaceConnection(Id $workspaceId, Id $connectionId): array
    {
        return $this->entityManager->getRepository(DelegatedCredentialEntity::class)->findBy([
            'workspace' => $workspaceId,
            'connection' => $connectionId,
        ]);
    }
}
