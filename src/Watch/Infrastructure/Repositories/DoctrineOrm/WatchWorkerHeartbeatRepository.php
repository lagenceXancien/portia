<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Watch\Domain\Entities\WatchWorkerHeartbeatEntity;
use Watch\Domain\Repositories\WatchWorkerHeartbeatRepositoryInterface;

final class WatchWorkerHeartbeatRepository extends AbstractRepository implements WatchWorkerHeartbeatRepositoryInterface
{
    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchWorkerHeartbeatEntity::class, 'watchWorker');
    }
    public function add(WatchWorkerHeartbeatEntity $heartbeat): static
    {
        $this->em->persist($heartbeat);
        return $this;
    }
    public function findByName(string $workerName): ?WatchWorkerHeartbeatEntity
    {
        $entity = $this->em->getRepository(WatchWorkerHeartbeatEntity::class)->findOneBy(['workerName' => $workerName]);
        return $entity instanceof WatchWorkerHeartbeatEntity ? $entity : null;
    }
}
