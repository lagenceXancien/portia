<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Shared\Domain\Repositories\RepositoryInterface;

interface CoachGenerationAttemptRepositoryInterface extends RepositoryInterface
{
    public function add(CoachGenerationAttemptEntity $attempt): static;

    public function remove(CoachGenerationAttemptEntity $attempt): static;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterByStatus(CoachGenerationStatus $status): static;

    public function recentFirst(): static;
}
