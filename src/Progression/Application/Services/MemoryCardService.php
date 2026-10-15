<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeImmutable;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\LearningEvaluationNextAction;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;

class MemoryCardService
{
    public function __construct(
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private ?MemoryCardContentGenerator $contentGenerator = null
    ) {
    }

    public function createFromAttempt(LearningActivityAttemptEntity $attempt): ?LearningMemoryCardEntity
    {
        $evaluation = $attempt->getEvaluationJson();
        $activity = $attempt->getActivity();
        $nextAction = (string) ($evaluation['next_step']['action'] ?? '');
        $issues = is_array($evaluation['issues'] ?? null) ? $evaluation['issues'] : [];
        $verdict = $attempt->getVerdict();
        $score = $attempt->getScore() ?? 0;
        $correctedAnswer = trim((string) ($evaluation['corrected_answer'] ?? ''));

        $shouldCreate = $nextAction === LearningEvaluationNextAction::CREATE_MEMORY_CARD->value
            || ($verdict !== LearningEvaluationVerdict::PASS && $issues !== [])
            || $score < 70;

        if (!$shouldCreate) {
            return null;
        }

        $issue = is_array($issues[0] ?? null) ? $issues[0] : [];
        $content = $this->contentGenerator?->generate($attempt);

        if ($content === null) {
            if ($correctedAnswer === '') {
                return null;
            }

            $content = [
                'front' => $this->frontFor($activity->getTitle(), (string) ($issue['explanation'] ?? '')),
                'back' => $correctedAnswer,
                'context' => $this->contextFor($activity->getPayload(), (string) ($issue['evidence'] ?? '')),
                'difficulty' => $this->difficultyFor($score),
            ];
        }

        $card = new LearningMemoryCardEntity(
            $activity->getGoal(),
            $this->limit((string) $content['front'], 220),
            $this->limit((string) $content['back'], 520),
            $this->limit((string) $content['context'], 260),
            $activity->getSession(),
            $activity
        );

        $generatedDifficulty = (string) ($content['difficulty'] ?? '');
        $difficulty = in_array($generatedDifficulty, ['hard', 'normal', 'easy'], true)
            ? $generatedDifficulty
            : $this->difficultyFor($score);
        $card
            ->setDifficulty($difficulty)
            ->scheduleNextReview(new DateTimeImmutable($this->initialReviewInterval($difficulty)));
        $this->memoryCards->add($card);
        $this->memoryCards->flush();

        return $card;
    }

    public function review(LearningMemoryCardEntity $card, int $masteryScore): LearningMemoryCardEntity
    {
        $score = max(0, min(100, $masteryScore));
        $interval = $this->reviewInterval($score, $card->getDifficulty());

        $card->review($score, new DateTimeImmutable($interval));
        $this->memoryCards->flush();

        return $card;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function contextFor(array $payload, string $evidence): string
    {
        $context = trim((string) ($payload['situation'] ?? $payload['source_text'] ?? $payload['context'] ?? ''));

        if ($context === '') {
            $context = trim($evidence);
        }

        return $context === '' ? __('Correction from your attempt.') : $context;
    }

    private function difficultyFor(int $score): string
    {
        return match (true) {
            $score < 45 => 'hard',
            $score < 70 => 'normal',
            default => 'easy',
        };
    }

    private function initialReviewInterval(string $difficulty): string
    {
        return match ($difficulty) {
            'hard' => '+12 hours',
            'easy' => '+3 days',
            default => '+1 day',
        };
    }

    private function reviewInterval(int $score, string $difficulty): string
    {
        return match (true) {
            $score < 40 => '+12 hours',
            $score < 70 => $difficulty === 'hard' ? '+1 day' : '+2 days',
            $score < 90 => match ($difficulty) {
                'hard' => '+4 days',
                'easy' => '+10 days',
                default => '+7 days',
            },
            default => match ($difficulty) {
                'hard' => '+7 days',
                'easy' => '+21 days',
                default => '+14 days',
            },
        };
    }

    private function frontFor(string $activityTitle, string $issueExplanation): string
    {
        $title = trim($activityTitle) ?: __('this activity');
        $issue = trim($issueExplanation);

        if ($issue !== '') {
            return $this->limit(__('How to fix “:title”? :issue', [':title' => $title, ':issue' => $issue]), 220);
        }

        return $this->limit(__('What to remember to get “:title” right?', [':title' => $title]), 220);
    }

    private function limit(string $value, int $maxLength): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?: $value);

        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $maxLength - 1)) . '...';
    }
}
