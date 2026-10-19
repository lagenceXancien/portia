<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

final class EnterpriseOnboardingRepository implements
    EnterpriseOnboardingRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(EnterpriseOnboardingDraftEntity $draft): void
    {
        $this->em->persist($draft);
    }

    public function findForWorkspaceAndId(
        Id $workspaceId,
        Id $draftId,
    ): ?EnterpriseOnboardingDraftEntity {
        return $this->em->getRepository(EnterpriseOnboardingDraftEntity::class)
            ->findOneBy(['id.value' => $draftId, 'workspace' => $workspaceId]);
    }

    public function findForWorkspaceAndTenant(
        Id $workspaceId,
        MicrosoftTenantId $tenantId,
    ): ?EnterpriseOnboardingDraftEntity {
        return $this->em->getRepository(EnterpriseOnboardingDraftEntity::class)
            ->findOneBy([
                'workspace' => $workspaceId,
                'expectedTenantId' => $tenantId->value,
            ]);
    }
}
