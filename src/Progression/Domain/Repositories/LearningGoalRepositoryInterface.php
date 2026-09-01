<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningGoalNotFoundException;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface LearningGoalRepositoryInterface extends RepositoryInterface
{
    public function add(LearningGoalEntity $goal): static;

    public function remove(LearningGoalEntity $goal): static;

    /**
     * @throws LearningGoalNotFoundException
     */
    public function ofId(Id $id): LearningGoalEntity;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByUser(UserEntity $user): static;

    public function filterByStatus(GoalStatus $status): static;

    public function filterByType(GoalType $type): static;

    public function sortByCreated(SortDirection $dir): static;
}
