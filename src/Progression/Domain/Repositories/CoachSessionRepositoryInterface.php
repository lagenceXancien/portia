<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use DateTimeInterface;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\CoachSessionNotFoundException;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface CoachSessionRepositoryInterface extends RepositoryInterface
{
    public function add(CoachSessionEntity $session): static;

    public function remove(CoachSessionEntity $session): static;

    /**
     * @throws CoachSessionNotFoundException
     */
    public function ofId(Id $id): CoachSessionEntity;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByUser(UserEntity $user): static;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterByStatus(CoachSessionStatus $status): static;

    public function generatedBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static;

    public function sortByGenerated(SortDirection $dir): static;

    public function filterByMinRelevance(int $min): static;

    public function sumMonthlyCost(WorkspaceEntity $workspace, DateTimeInterface $monthStart): float;
}
