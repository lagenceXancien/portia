<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityNotFoundException;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface LearningActivityRepositoryInterface extends RepositoryInterface
{
    public function add(LearningActivityEntity $activity): static;

    public function remove(LearningActivityEntity $activity): static;

    /**
     * @throws LearningActivityNotFoundException
     */
    public function ofId(Id $id): LearningActivityEntity;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterBySession(CoachSessionEntity $session): static;

    public function filterByStatus(LearningActivityStatus $status): static;

    public function manualOrder(): static;
}
