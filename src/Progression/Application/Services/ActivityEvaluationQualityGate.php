<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\ValueObjects\LearningEvaluationNextAction;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;

class ActivityEvaluationQualityGate
{
    private const STOP_WORDS = [
        'action',
        'avec',
        'dans',
        'des',
        'elle',
        'elles',
        'pour',
        'que',
        'qui',
        'sans',
        'sur',
        'the',
        'this',
        'une',
        'user',
        'vous',
        'with',
    ];

    /**
     * @param array<string,mixed> $evaluation
     */
    public function assertAcceptable(
        array $evaluation,
        LearningActivityAttemptEntity $attempt
    ): void {
        if ((string) ($evaluation['attempt_id'] ?? '') !== (string) $attempt->getId()) {
            throw new InvalidArgumentException('Activity evaluation attempt_id does not match the submitted attempt.');
        }

        $score = (int) ($evaluation['score'] ?? -1);
        $verdict = LearningEvaluationVerdict::tryFrom((string) ($evaluation['verdict'] ?? ''));
        $nextAction = LearningEvaluationNextAction::tryFrom((string) ($evaluation['next_step']['action'] ?? ''));
        $delta = is_array($evaluation['mastery_delta'] ?? null) ? (float) ($evaluation['mastery_delta']['change'] ?? 0) : 0.0;
        $issues = is_array($evaluation['issues'] ?? null) ? $evaluation['issues'] : [];

        if (!$verdict instanceof LearningEvaluationVerdict || !$nextAction instanceof LearningEvaluationNextAction) {
            throw new InvalidArgumentException('Activity evaluation verdict or next action is not supported.');
        }

        $this->assertMasteryTargetExists($evaluation, $attempt);

        if ($score >= 70 && $verdict !== LearningEvaluationVerdict::PASS) {
            throw new InvalidArgumentException('High score evaluations must use a pass verdict.');
        }

        if ($score < 70 && $verdict === LearningEvaluationVerdict::PASS) {
            throw new InvalidArgumentException('Pass verdict requires a score of at least 70.');
        }

        if ($score >= 70 && $delta < 0) {
            throw new InvalidArgumentException('Passing evaluations cannot reduce mastery.');
        }

        if ($score < 45 && $delta > 0) {
            throw new InvalidArgumentException('Weak evaluations cannot increase mastery.');
        }

        if ($verdict === LearningEvaluationVerdict::PASS && $this->hasHighSeverityIssue($issues)) {
            throw new InvalidArgumentException('Pass verdict cannot contain high severity issues.');
        }

        if ($verdict !== LearningEvaluationVerdict::PASS && $issues === []) {
            throw new InvalidArgumentException('Non-passing evaluations must identify at least one issue.');
        }

        $this->assertNextActionMatchesVerdict($verdict, $nextAction);
        $this->assertUsefulCorrection($evaluation, $verdict, $attempt);
    }

    /**
     * @param array<int,mixed> $issues
     */
    private function hasHighSeverityIssue(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (is_array($issue) && ($issue['severity'] ?? null) === 'high') {
                return true;
            }
        }

        return false;
    }

    private function assertNextActionMatchesVerdict(
        LearningEvaluationVerdict $verdict,
        LearningEvaluationNextAction $nextAction
    ): void {
        $allowed = match ($verdict) {
            LearningEvaluationVerdict::PASS => [
                LearningEvaluationNextAction::CONTINUE,
                LearningEvaluationNextAction::INCREASE_DIFFICULTY,
                LearningEvaluationNextAction::CREATE_MEMORY_CARD,
            ],
            LearningEvaluationVerdict::RETRY => [
                LearningEvaluationNextAction::RETRY,
                LearningEvaluationNextAction::REMEDIATE,
            ],
            LearningEvaluationVerdict::REMEDIATE, LearningEvaluationVerdict::FAIL => [
                LearningEvaluationNextAction::REMEDIATE,
                LearningEvaluationNextAction::RETRY,
            ],
        };

        if (!in_array($nextAction, $allowed, true)) {
            throw new InvalidArgumentException('Activity evaluation next action is inconsistent with verdict.');
        }
    }

    /**
     * @param array<string,mixed> $evaluation
     */
    private function assertUsefulCorrection(
        array $evaluation,
        LearningEvaluationVerdict $verdict,
        LearningActivityAttemptEntity $attempt
    ): void {
        $correctedAnswer = trim((string) ($evaluation['corrected_answer'] ?? ''));
        $whyItIsBetter = trim((string) ($evaluation['why_it_is_better'] ?? ''));
        $submittedAnswer = trim((string) $attempt->getAnswerText());

        if ($verdict !== LearningEvaluationVerdict::PASS && strlen($correctedAnswer) < 12) {
            throw new InvalidArgumentException('Non-passing evaluations must provide a useful corrected answer.');
        }

        if (
            $verdict !== LearningEvaluationVerdict::PASS
            && $submittedAnswer !== ''
            && $this->normalizedText($correctedAnswer) === $this->normalizedText($submittedAnswer)
        ) {
            throw new InvalidArgumentException('Non-passing evaluations must provide a correction different from the submitted answer.');
        }

        if ($verdict !== LearningEvaluationVerdict::PASS) {
            $this->assertCorrectionAnchoredToActivity($correctedAnswer, $attempt);
        }

        if (strlen($whyItIsBetter) < 12) {
            throw new InvalidArgumentException('Activity evaluation must explain why the correction is better.');
        }
    }

    private function assertCorrectionAnchoredToActivity(
        string $correctedAnswer,
        LearningActivityAttemptEntity $attempt
    ): void {
        $activity = $attempt->getActivity();
        $activityTokens = $this->tokens($this->payloadText($activity->getPayload()));

        if ($activityTokens === []) {
            return;
        }

        $correctionTokens = $this->tokens($correctedAnswer);

        // Language coaching corrections are written in the target language while
        // the activity context stays in the user's language, so raw token overlap
        // is structurally low there.
        $isLanguageCoach = $activity->getGoal()->getCoachType()->value === 'english';
        $minimumOverlap = ($isLanguageCoach || count($activityTokens) <= 4) ? 1 : 2;

        if (count(array_intersect($activityTokens, $correctionTokens)) < $minimumOverlap) {
            throw new InvalidArgumentException('Non-passing evaluations must provide a correction anchored in the activity context.');
        }
    }

    /**
     * @param array<string,mixed> $evaluation
     */
    private function assertMasteryTargetExists(
        array $evaluation,
        LearningActivityAttemptEntity $attempt
    ): void {
        $targetId = trim((string) ($evaluation['mastery_delta']['target_id'] ?? ''));
        $targets = $this->sessionMasteryTargetIds($attempt);

        if ($targetId === '' || $targets === []) {
            return;
        }

        if (!in_array($targetId, $targets, true)) {
            throw new InvalidArgumentException('Activity evaluation mastery target is not part of the session.');
        }
    }

    /**
     * @return array<int,string>
     */
    private function sessionMasteryTargetIds(LearningActivityAttemptEntity $attempt): array
    {
        $targets = $attempt->getSession()->getContent()['mastery_targets'] ?? [];

        if (!is_array($targets)) {
            return [];
        }

        $ids = [];

        foreach ($targets as $target) {
            if (!is_array($target)) {
                continue;
            }

            $id = trim((string) ($target['id'] ?? ''));

            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function normalizedText(string $value): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $value)));
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function payloadText(array $payload): string
    {
        $parts = [];

        array_walk_recursive($payload, static function (mixed $value) use (&$parts): void {
            if (is_string($value) && trim($value) !== '') {
                $parts[] = $value;
            }
        });

        return implode(' ', $parts);
    }

    /**
     * @return array<int,string>
     */
    private function tokens(string $value): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', $value, $matches);
        $tokens = [];

        foreach ($matches[0] ?? [] as $rawToken) {
            $token = strtolower(trim($rawToken));
            $isAcronym = strtoupper($rawToken) === $rawToken && strlen($rawToken) >= 2;

            if ((strlen($token) < 4 && !$isAcronym) || in_array($token, self::STOP_WORDS, true)) {
                continue;
            }

            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }
}
