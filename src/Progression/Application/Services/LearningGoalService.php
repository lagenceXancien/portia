<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\ValueObjects\GoalType;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class LearningGoalService
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private CoachTypeResolver $coachTypeResolver
    ) {
    }

    public function create(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        GoalType $goalType,
        bool $flush = true
    ): LearningGoalEntity {
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            $title,
            $goalType,
            $this->coachTypeResolver->resolve($goalType)
        );

        $this->goals->add($goal);

        if ($flush) {
            $this->goals->flush();
        }

        return $goal;
    }
}
