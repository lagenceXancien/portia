<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Watch\Application\Services\WatchQuotaTransactionInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class DoctrineWatchQuotaTransaction implements WatchQuotaTransactionInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function forWorkspace(WorkspaceEntity $workspace, callable $operation): mixed
    {
        return $this->entityManager->getConnection()->transactional(
            function () use ($workspace, $operation): mixed {
                $this->lockWorkspace($workspace);
                return $operation();
            },
        );
    }

    public function forWatch(
        WatchEntity $watch,
        callable $operation,
        ?WatchRunEntity $run = null,
    ): mixed {
        return $this->forWorkspace(
            $watch->getWorkspace(),
            function () use ($watch, $operation, $run): mixed {
                if (!$this->isSqlite()) {
                    $this->entityManager->lock($watch, LockMode::PESSIMISTIC_WRITE);
                    if ($run !== null) {
                        $this->entityManager->lock($run, LockMode::PESSIMISTIC_WRITE);
                    }
                }
                return $operation();
            },
        );
    }

    private function lockWorkspace(WorkspaceEntity $workspace): void
    {
        if ($this->isSqlite()) {
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE workspace SET id = id WHERE id = :id',
                ['id' => $workspace->getId()->getValue()->getBytes()],
                ['id' => Types::BINARY],
            );
            return;
        }
        $this->entityManager->lock($workspace, LockMode::PESSIMISTIC_WRITE);
    }

    private function isSqlite(): bool
    {
        return $this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }
}
