<?php

declare(strict_types=1);

namespace Progression\Domain\Repositories;

use DateTimeInterface;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\LearningMemoryCardNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface LearningMemoryCardRepositoryInterface extends RepositoryInterface
{
    public function add(LearningMemoryCardEntity $card): static;

    public function remove(LearningMemoryCardEntity $card): static;

    /**
     * @throws LearningMemoryCardNotFoundException
     */
    public function ofId(Id $id): LearningMemoryCardEntity;

    public function filterByGoal(LearningGoalEntity $goal): static;

    public function filterBySession(CoachSessionEntity $session): static;

    public function dueBefore(DateTimeInterface $date): static;

    public function nextReviewFirst(): static;
}
