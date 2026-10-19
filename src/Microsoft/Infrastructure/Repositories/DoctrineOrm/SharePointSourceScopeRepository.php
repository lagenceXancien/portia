<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Microsoft\Domain\ValueObjects\SharePointSourceState;

final readonly class SharePointSourceScopeRepository implements SharePointSourceScopeRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em) {}
    public function add(SharePointSourceScopeEntity $source): void { $this->em->persist($source); }
    public function remove(SharePointSourceScopeEntity $source): void { $this->em->remove($source); }
    public function findForWorkspaceAndId(Id $workspaceId, Id $sourceId): ?SharePointSourceScopeEntity
    {
        return $this->em->getRepository(SharePointSourceScopeEntity::class)->findOneBy(['workspace' => $workspaceId, 'id.value' => $sourceId]);
    }
    public function findForBinding(Id $workspaceId, SharePointBindingEntity $binding): ?SharePointSourceScopeEntity
    {
        return $this->em->getRepository(SharePointSourceScopeEntity::class)->findOneBy(['workspace' => $workspaceId, 'binding' => $binding]);
    }
    public function listForWorkspace(Id $workspaceId): array
    {
        return $this->em->getRepository(SharePointSourceScopeEntity::class)->findBy(['workspace' => $workspaceId], ['createdAt' => 'ASC']);
    }
    public function listNeedingSync(int $limit = 10): array
    {
        return $this->em->createQueryBuilder()->select('source')
            ->from(SharePointSourceScopeEntity::class, 'source')
            ->andWhere('source.state IN (:states)')
            // AVAILABLE only means that at least one document is usable. It may
            // still have pages/dossiers to discover, or be due for its next
            // lightweight reconciliation pass.
            ->setParameter('states', [
                SharePointSourceState::PREPARING->value,
                SharePointSourceState::AVAILABLE->value,
                SharePointSourceState::INTERRUPTED->value,
                // Recheck configuration and empty sources so repaired credentials
                // or newly added documents recover without recreating the source.
                SharePointSourceState::ACTION_REQUIRED->value,
            ])
            ->orderBy('source.updatedAt', 'ASC')->setMaxResults(min(25, max(1, $limit)))
            ->getQuery()->getResult();
    }
}
