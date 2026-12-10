<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Repositories\DoctrineOrm;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Domain\ValueObjects\ComposioConnectionState;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;

final class ComposioConnectionRepository implements ComposioConnectionRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ComposioConnectionEntity $connection): void
    {
        $this->entityManager->persist($connection);
    }

    public function remove(ComposioConnectionEntity $connection): void
    {
        $this->entityManager->remove($connection);
    }

    public function findForUserAndToolkit(
        Id $workspaceId,
        Id $userId,
        string $toolkit,
    ): ?ComposioConnectionEntity {
        return $this->entityManager
            ->getRepository(ComposioConnectionEntity::class)
            ->findOneBy([
                'workspace' => $workspaceId,
                'user' => $userId,
                'toolkit' => strtolower(trim($toolkit)),
            ]);
    }

    public function listForSubject(Id $userId): array
    {
        return array_values(
            $this->entityManager
                ->getRepository(ComposioConnectionEntity::class)
                ->findBy(['user' => $userId], ['toolkit' => 'ASC'])
        );
    }

    public function listForUser(Id $workspaceId, Id $userId): array
    {
        return array_values(
            $this->entityManager
                ->getRepository(ComposioConnectionEntity::class)
                ->findBy(
                    [
                        'workspace' => $workspaceId,
                        'user' => $userId,
                    ],
                    ['toolkit' => 'ASC'],
                )
        );
    }

    public function listActive(int $limit = 100, int $offset = 0): array
    {
        return array_values(
            $this->entityManager
                ->getRepository(ComposioConnectionEntity::class)
                ->findBy(
                    ['state' => ComposioConnectionState::ACTIVE],
                    ['updatedAt' => 'ASC'],
                    max(1, min($limit, 200)),
                    max(0, $offset),
                )
        );
    }
}
