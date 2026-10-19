<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchFeedbackEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchFeedbackRepositoryInterface;

final class WatchFeedbackRepository extends AbstractRepository implements WatchFeedbackRepositoryInterface
{
    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, WatchFeedbackEntity::class, 'watchFeedback');
    }

    public function add(WatchFeedbackEntity $feedback): static
    {
        $this->em->persist($feedback);
        return $this;
    }

    public function findForSignalAndUser(WatchSignalEntity $signal, UserEntity $user): ?WatchFeedbackEntity
    {
        $entity = $this->em->getRepository(WatchFeedbackEntity::class)->findOneBy([
            'signal' => $signal,
            'user' => $user,
        ]);
        return $entity instanceof WatchFeedbackEntity ? $entity : null;
    }
}
