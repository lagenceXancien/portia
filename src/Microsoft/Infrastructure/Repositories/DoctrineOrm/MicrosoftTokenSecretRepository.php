<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTokenSecretEntity;
use Microsoft\Domain\Repositories\MicrosoftTokenSecretRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class MicrosoftTokenSecretRepository implements MicrosoftTokenSecretRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(MicrosoftTokenSecretEntity $secret): void
    {
        $this->entityManager->persist($secret);
    }

    public function findForWorkspaceCredential(
        Id $workspaceId,
        DelegatedCredentialEntity $credential,
    ): ?MicrosoftTokenSecretEntity {
        return $this->entityManager->getRepository(MicrosoftTokenSecretEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'credential' => $credential,
        ]);
    }
}
