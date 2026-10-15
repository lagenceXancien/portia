<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;

interface WatchSignalRepositoryInterface extends RepositoryInterface
{
    public function add(WatchSignalEntity $signal): static;
    public function find(Id $identifier): ?WatchSignalEntity;
    public function findByRunSemantic(WatchRunEntity $run, string $semanticKey): ?WatchSignalEntity;
    public function filterByWatch(WatchEntity $watch): static;
    public function filterByRun(WatchRunEntity $run): static;
    public function filterReviewQueue(WatchEntity $watch): static;
    public function countUnseen(WatchEntity $watch, ?DateTimeInterface $since): int;
    /** @return Iterator<WatchSignalEntity> */
    public function forDigest(WatchEntity $watch, DateTimeInterface $start, DateTimeInterface $end): Iterator;
}
