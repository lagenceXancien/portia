<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ActivityLearningSourceRepositoryInterface extends RepositoryInterface
{
    public function add(ActivityLearningSourceEntity $source): static;

    public function remove(ActivityLearningSourceEntity $source): static;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByUser(UserEntity $user): static;

    public function filterByType(ActivityLearningSourceType $type): static;

    public function excludeSensitivity(SensitivityLevel $sensitivityLevel): static;

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static;

    public function sortByCreated(SortDirection $dir): static;
}
