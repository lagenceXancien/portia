<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

final class MicrosoftTenantConnectionRepository implements MicrosoftTenantConnectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function add(MicrosoftTenantConnectionEntity $connection): void
    {
        $this->em->persist($connection);
    }

    public function findForWorkspaceAndTenant(Id $workspaceId, MicrosoftTenantId $tenantId): ?MicrosoftTenantConnectionEntity
    {
        return $this->em->getRepository(MicrosoftTenantConnectionEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'tenantId' => $tenantId->value,
        ]);
    }

    public function findForWorkspaceAndId(Id $workspaceId, Id $connectionId): ?MicrosoftTenantConnectionEntity
    {
        return $this->em->getRepository(MicrosoftTenantConnectionEntity::class)->findOneBy([
            'id.value' => $connectionId,
            'workspace' => $workspaceId,
        ]);
    }

    public function listForWorkspace(Id $workspaceId): array
    {
        return $this->em->getRepository(MicrosoftTenantConnectionEntity::class)
            ->findBy(['workspace' => $workspaceId], ['createdAt' => 'ASC']);
    }
    public function listActive(int $limit = 20): array
    {
        return $this->em->getRepository(MicrosoftTenantConnectionEntity::class)->findBy(
            ['state' => \Microsoft\Domain\ValueObjects\MicrosoftConnectionState::ACTIVE],
            ['updatedAt' => 'ASC'],
            min(100, max(1, $limit)),
        );
    }
    public function listActiveAfter(?Id $afterId, int $limit = 20): array
    {
        if ($limit < 1 || $limit > 100) { throw new \InvalidArgumentException('Invalid Microsoft maintenance page size.'); }
        $query = $this->em->createQueryBuilder()->select('connection')->from(MicrosoftTenantConnectionEntity::class, 'connection')
            ->where('connection.state = :active')->setParameter('active', \Microsoft\Domain\ValueObjects\MicrosoftConnectionState::ACTIVE->value)
            ->orderBy('connection.id.value', 'ASC')->setMaxResults($limit);
        if ($afterId !== null) {
            $query->andWhere('connection.id.value > :after')->setParameter('after', $afterId->getValue(), \Ramsey\Uuid\Doctrine\UuidBinaryType::NAME);
        }
        return $query->getQuery()->getResult();
    }

}
