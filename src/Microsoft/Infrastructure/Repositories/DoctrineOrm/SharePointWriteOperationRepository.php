<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Shared\Domain\ValueObjects\Id;

final class SharePointWriteOperationRepository implements SharePointWriteOperationRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointWriteOperationEntity $operation): void
    {
        $this->em->persist($operation);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointWriteOperationEntity
    {
        return $this->em->getRepository(SharePointWriteOperationEntity::class)->findOneBy([
            'workspace' => $workspaceId, 'id.value' => $id,
        ]);
    }
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?SharePointWriteOperationEntity
    {
        return $this->em->getRepository(SharePointWriteOperationEntity::class)->findOneBy([
            'workspace' => $workspaceId, 'idempotencyKey' => $key,
        ]);
    }
    public function countActiveForWorkspace(Id $workspaceId): int
    {
        return $this->count(['operation.workspace = :scope'], ['scope' => $workspaceId]);
    }
    public function countActiveForTenant(string $tenantId): int
    {
        return $this->count(['connection.tenantId = :scope'], ['scope' => strtolower($tenantId)], true);
    }
    public function listActiveForWorkspaceSite(Id $workspaceId, Id $siteId, int $limit = 100): array
    {
        return $this->em->createQueryBuilder()
            ->select('operation')
            ->from(SharePointWriteOperationEntity::class, 'operation')
            ->innerJoin('operation.binding', 'binding')
            ->innerJoin('binding.site', 'site')
            ->andWhere('operation.workspace = :workspace')
            ->andWhere('site.id.value = :site')
            ->andWhere('operation.state IN (:states)')
            ->setParameter('workspace', $workspaceId, 'uuid_binary')
            ->setParameter('site', $siteId, 'uuid_binary')
            ->setParameter('states', [
                SharePointWriteState::PENDING->value,
                SharePointWriteState::AUTHORIZED->value,
                SharePointWriteState::RUNNING->value,
            ])
            ->setMaxResults(min(500, max(1, $limit)))
            ->getQuery()->getResult();
    }
    /** @param list<string> $where @param array<string,mixed> $parameters */
    private function count(array $where, array $parameters, bool $joinTenant = false): int
    {
        $builder = $this->em->createQueryBuilder()
            ->select('COUNT(operation.id.value)')
            ->from(SharePointWriteOperationEntity::class, 'operation');
        if ($joinTenant) {
            $builder->innerJoin('operation.binding', 'binding')
                ->innerJoin('binding.site', 'site')
                ->innerJoin('site.connection', 'connection');
        }
        foreach ($where as $clause) {
            $builder->andWhere($clause);
        }
        $builder->andWhere('operation.state IN (:states)')
            ->setParameter('states', [
                SharePointWriteState::PENDING->value,
                SharePointWriteState::AUTHORIZED->value,
                SharePointWriteState::RUNNING->value,
            ]);
        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value, $value instanceof Id ? 'uuid_binary' : 'string');
        }
        return (int) $builder->getQuery()->getSingleScalarResult();
    }
}
