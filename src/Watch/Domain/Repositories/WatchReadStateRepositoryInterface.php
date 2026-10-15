<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchReadStateEntity;

interface WatchReadStateRepositoryInterface extends RepositoryInterface
{
    public function add(WatchReadStateEntity $state): static;

    public function findFor(UserEntity $user, WatchEntity $watch): ?WatchReadStateEntity;
}
