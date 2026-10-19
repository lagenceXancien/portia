<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchSourceEntity;

interface WatchSourceRepositoryInterface extends RepositoryInterface
{
    public function add(WatchSourceEntity $source): static;
    public function findByValue(WatchEntity $watch, string $value): ?WatchSourceEntity;
    public function filterByWatch(WatchEntity $watch): static;
    public function countActiveCollectableSourcesByWatch(WatchEntity $watch): int;
}
