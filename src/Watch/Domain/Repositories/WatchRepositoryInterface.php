<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Iterator;
use DateTimeImmutable;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;

interface WatchRepositoryInterface extends RepositoryInterface
{
    public function add(WatchEntity $watch): static;
    public function remove(WatchEntity $watch): static;
    public function find(Id $identifier): ?WatchEntity;
    public function findByLegacyWebMonitorId(Id $identifier): ?WatchEntity;
    public function filterByFolder(WorkFolderEntity $folder): static;
    /** @return Iterator<WatchEntity> */
    public function dueActive(int $limit = 100): Iterator;
    /** @return Iterator<WatchEntity> */
    public function dueDigests(DateTimeImmutable $now, int $limit = 100): Iterator;
    public function countActiveByWorkspace(WorkspaceEntity $workspace): int;
    public function countByStatus(WatchStatus $status): int;
    public function countByHealth(WatchHealth $health): int;
}
