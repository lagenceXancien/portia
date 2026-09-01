<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\CoachSessionFeedbackEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Progression\Domain\ValueObjects\CoachSessionFeedbackRating;
use Shared\Domain\ValueObjects\MaxResults;

class CoachFeedbackContextBuilder
{
    public function __construct(
        private CoachSessionFeedbackRepositoryInterface $feedback
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function build(LearningGoalEntity $goal, int $limit = 5): array
    {
        $items = $this->feedback
            ->filterByGoal($goal)
            ->recentFirst()
            ->setMaxResults(new MaxResults(max(1, $limit)));

        $ratings = [];
        $comments = [];
        $adjustments = [];

        foreach ($items as $feedback) {
            /** @var CoachSessionFeedbackEntity $feedback */
            $rating = $feedback->getRating();
            $ratings[$rating->value] = ($ratings[$rating->value] ?? 0) + 1;

            if ($feedback->getComment()) {
                $comments[] = $feedback->getComment();
            }

            if ($rating === CoachSessionFeedbackRating::TOO_EASY || $feedback->getDifficulty() === 'too_easy') {
                $adjustments[] = 'Increase difficulty slightly.';
            }

            if ($rating === CoachSessionFeedbackRating::TOO_DIFFICULT || $feedback->getDifficulty() === 'too_difficult') {
                $adjustments[] = 'Reduce difficulty and add more scaffolding.';
            }

            if ($rating === CoachSessionFeedbackRating::NOT_RELEVANT || $feedback->getRelevance() === 'low') {
                $adjustments[] = 'Stay closer to the authorized work sources.';
            }
        }

        if ($ratings === []) {
            return [];
        }

        return [
            'goal_id' => (string) $goal->getId(),
            'recent_ratings' => $ratings,
            'recent_comments' => array_slice($comments, 0, 3),
            'adjustments' => array_values(array_unique($adjustments)),
        ];
    }
}
