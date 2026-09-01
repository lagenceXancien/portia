<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Shared\Domain\Repositories\RepositoryInterface;

interface CoachSessionFeedbackRepositoryInterface extends RepositoryInterface
{
    public function add(CoachSessionFeedbackEntity $feedback): static;

    public function remove(CoachSessionFeedbackEntity $feedback): static;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterBySession(CoachSessionEntity $session): static;

    public function recentFirst(): static;
}
