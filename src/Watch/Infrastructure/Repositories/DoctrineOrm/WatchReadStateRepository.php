<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchReadStateEntity;
use Watch\Domain\Repositories\WatchReadStateRepositoryInterface;

final class WatchReadStateRepository extends AbstractRepository implements WatchReadStateRepositoryInterface
{
    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchReadStateEntity::class, 'watchReadState');
    }

    #[Override]
    public function add(WatchReadStateEntity $state): static
    {
        $this->em->persist($state);
        return $this;
    }

    #[Override]
    public function findFor(UserEntity $user, WatchEntity $watch): ?WatchReadStateEntity
    {
        // Passing the entities lets Doctrine bind the identifiers itself; raw
        // bytes would be rejected by the uuid_binary converter.
        $entity = $this->em->getRepository(WatchReadStateEntity::class)->findOneBy([
            'user' => $user,
            'watch' => $watch,
        ]);

        return $entity instanceof WatchReadStateEntity ? $entity : null;
    }
}
