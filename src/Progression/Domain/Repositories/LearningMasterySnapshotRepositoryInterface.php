<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Exceptions\LearningMasterySnapshotNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface LearningMasterySnapshotRepositoryInterface extends RepositoryInterface
{
    public function add(LearningMasterySnapshotEntity $snapshot): static;

    public function remove(LearningMasterySnapshotEntity $snapshot): static;

    /**
     * @throws LearningMasterySnapshotNotFoundException
     */
    public function ofId(Id $id): LearningMasterySnapshotEntity;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterByTargetKey(string $targetKey): static;
}
