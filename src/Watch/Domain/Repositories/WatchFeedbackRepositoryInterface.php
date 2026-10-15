<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use Shared\Domain\Repositories\RepositoryInterface;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Entities\WatchFeedbackEntity;
use Watch\Domain\Entities\WatchSignalEntity;

interface WatchFeedbackRepositoryInterface extends RepositoryInterface
{
    public function add(WatchFeedbackEntity $feedback): static;
    public function findForSignalAndUser(WatchSignalEntity $signal, UserEntity $user): ?WatchFeedbackEntity;
}
