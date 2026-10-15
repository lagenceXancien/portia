<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Shared\Domain\ValueObjects\Id;

final class SharePointImportJobRepository implements SharePointImportJobRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointImportJobEntity $job): void
    {
        $this->em->persist($job);
    }
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointImportJobEntity
    {
        return $this->em->getRepository(SharePointImportJobEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'id.value' => $id,
        ]);
    }
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?SharePointImportJobEntity
    {
        return $this->em->getRepository(SharePointImportJobEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'idempotencyKey' => $key,
        ]);
    }
    public function findProcessable(Id $id): ?SharePointImportJobEntity
    {
        $job = $this->em->getRepository(SharePointImportJobEntity::class)->findOneBy(['id.value' => $id]);
        return $job !== null && (
            $job->getState() === SharePointImportState::QUEUED
            || $job->isReadyForRetry()
        ) ? $job : null;
    }
    public function findById(Id $id): ?SharePointImportJobEntity
    {
        return $this->em->getRepository(SharePointImportJobEntity::class)->findOneBy(['id.value' => $id]);
    }
    public function listProcessable(int $limit): array
    {
        return $this->em->createQueryBuilder()
            ->select('job')
            ->from(SharePointImportJobEntity::class, 'job')
            ->andWhere('job.state = :queued OR (job.state = :retry AND job.nextAttemptAt <= :now)')
            ->setParameter('queued', SharePointImportState::QUEUED)
            ->setParameter('retry', SharePointImportState::RETRY_WAIT)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('job.createdAt', 'ASC')
            ->setMaxResults(min(500, max(1, $limit)))
            ->getQuery()->getResult();
    }
    public function listInterruptedBefore(\DateTimeImmutable $cutoff, int $limit): array
    {
        return $this->em->createQueryBuilder()
            ->select('job')
            ->from(SharePointImportJobEntity::class, 'job')
            ->andWhere('job.state IN (:states)')
            ->andWhere('job.updatedAt < :cutoff')
            ->setParameter('states', [
                SharePointImportState::DOWNLOADING->value,
                SharePointImportState::SCANNING->value,
                SharePointImportState::EXTRACTING->value,
                SharePointImportState::INDEXING->value,
            ])
            ->setParameter('cutoff', $cutoff)
            ->orderBy('job.updatedAt', 'ASC')
            ->setMaxResults(min(100, max(1, $limit)))
            ->getQuery()->getResult();
    }
    public function hasProcessingForDriveItem(Id $workspaceId, Id $driveId, string $itemId, Id $exceptJobId): bool
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(job.id.value)')
            ->from(SharePointImportJobEntity::class, 'job')
            ->innerJoin('job.binding', 'binding')
            ->andWhere('job.workspace = :workspace')
            ->andWhere('binding.drive = :drive')
            ->andWhere('job.itemId = :item')
            ->andWhere('job.id.value <> :except')
            ->andWhere('job.state IN (:states)')
            ->setParameter('workspace', $workspaceId, 'uuid_binary')
            ->setParameter('drive', $driveId, 'uuid_binary')
            ->setParameter('item', $itemId)
            ->setParameter('except', $exceptJobId, 'uuid_binary')
            ->setParameter('states', [
                SharePointImportState::DOWNLOADING->value, SharePointImportState::SCANNING->value,
                SharePointImportState::EXTRACTING->value, SharePointImportState::INDEXING->value,
            ])
            ->getQuery()->getSingleScalarResult() > 0;
    }

    public function countActiveForWorkspace(Id $workspaceId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(job.id.value)')
            ->from(SharePointImportJobEntity::class, 'job')
            ->andWhere('job.workspace = :workspace')
            ->andWhere('job.state IN (:states)')
            ->setParameter('workspace', $workspaceId, 'uuid_binary')
            ->setParameter('states', $this->activeStates())
            ->getQuery()
            ->getSingleScalarResult();
    }
    public function countActiveForTenant(string $tenantId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(job.id.value)')
            ->from(SharePointImportJobEntity::class, 'job')
            ->innerJoin('job.binding', 'binding')
            ->innerJoin('binding.site', 'site')
            ->innerJoin('site.connection', 'connection')
            ->andWhere('connection.tenantId = :tenant')
            ->andWhere('job.state IN (:states)')
            ->setParameter('tenant', strtolower($tenantId))
            ->setParameter('states', $this->activeStates())
            ->getQuery()
            ->getSingleScalarResult();
    }
    public function listForWorkspaceAndState(Id $workspaceId, SharePointImportState $state, int $limit): array
    {
        return $this->em->getRepository(SharePointImportJobEntity::class)->findBy(
            ['workspace' => $workspaceId, 'state' => $state],
            ['createdAt' => 'ASC'],
            min(100, max(1, $limit)),
        );
    }
    public function listActiveForWorkspaceSite(Id $workspaceId, Id $siteId, int $limit = 100): array
    {
        return $this->em->createQueryBuilder()
            ->select('job')
            ->from(SharePointImportJobEntity::class, 'job')
            ->innerJoin('job.binding', 'binding')
            ->innerJoin('binding.site', 'site')
            ->andWhere('job.workspace = :workspace')
            ->andWhere('site.id.value = :site')
            ->andWhere('job.state IN (:states)')
            ->setParameter('workspace', $workspaceId, 'uuid_binary')
            ->setParameter('site', $siteId, 'uuid_binary')
            ->setParameter('states', $this->activeStates())
            ->setMaxResults(min(500, max(1, $limit)))
            ->getQuery()->getResult();
    }
    public function listForBinding(Id $workspaceId, Id $bindingId, int $limit = 2000): array
    {
        return $this->em->getRepository(SharePointImportJobEntity::class)->findBy(
            ['workspace' => $workspaceId, 'binding' => $bindingId],
            ['createdAt' => 'ASC'],
            min(5000, max(1, $limit)),
        );
    }

    /** @return list<string> */
    private function activeStates(): array
    {
        return [
            SharePointImportState::QUEUED->value,
            SharePointImportState::RETRY_WAIT->value,
            SharePointImportState::DOWNLOADING->value,
            SharePointImportState::SCANNING->value,
            SharePointImportState::EXTRACTING->value,
            SharePointImportState::INDEXING->value,
        ];
    }
}
