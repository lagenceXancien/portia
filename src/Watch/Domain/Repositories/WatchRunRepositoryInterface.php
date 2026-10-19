<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use DateTimeImmutable;
use Iterator;
use Watch\Domain\ValueObjects\WatchRunStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WatchRunRepositoryInterface extends RepositoryInterface
{
    public function add(WatchRunEntity $run): static;
    public function find(Id $identifier): ?WatchRunEntity;
    public function findByIdempotencyKey(WatchEntity $watch, string $key): ?WatchRunEntity;
    public function filterByWatch(WatchEntity $watch): static;
    /** @return Iterator<WatchRunEntity> */
    public function failedOrPartial(int $limit = 100): Iterator;
    /** @return Iterator<WatchRunEntity> */
    public function pipelineArtifactsExpiredBefore(DateTimeImmutable $before, int $limit = 100): Iterator;
    /** @return array<string,int|float> */
    public function usageSince(DateTimeImmutable $since, ?WorkspaceEntity $workspace = null): array;
    public function countByStatusSince(WatchRunStatus $status, DateTimeImmutable $since): int;
}
