<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Exceptions\LearningActivityAttemptNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface LearningActivityAttemptRepositoryInterface extends RepositoryInterface
{
    public function add(LearningActivityAttemptEntity $attempt): static;

    public function remove(LearningActivityAttemptEntity $attempt): static;

    /**
     * @throws LearningActivityAttemptNotFoundException
     */
    public function ofId(Id $id): LearningActivityAttemptEntity;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterBySession(CoachSessionEntity $session): static;

    public function filterByActivity(LearningActivityEntity $activity): static;

    public function recentFirst(): static;
}
