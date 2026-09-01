<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Psr\Log\LoggerInterface;
use Throwable;

class MemoryCardContentGenerator
{
    public const SCHEMA_VERSION = 'memory_card.v1';

    public function __construct(
        private ?LoggerInterface $logger = null,
        private ?CoachRuntimeAssistantAdapter $runtimeAdapter = null
    ) {
    }

    /**
     * @return null|array{front:string,back:string,context:string,difficulty:string,ai_cost?:float}
     */
    public function generate(LearningActivityAttemptEntity $attempt): ?array
    {
        $activity = $attempt->getActivity();

        if ($this->runtimeAdapter === null) {
            $this->logger?->warning('Coach runtime memory adapter is missing.', [
                'activity_id' => (string) $activity->getId(),
                'activity_type' => $activity->getType()->value,
                'attempt_id' => (string) $attempt->getId(),
            ]);

            return null;
        }

        return $this->generateWithRuntime($activity, $attempt);
    }

    /**
     * @return null|array{front:string,back:string,context:string,difficulty:string,ai_cost?:float}
     */
    private function generateWithRuntime(
        LearningActivityEntity $activity,
        LearningActivityAttemptEntity $attempt
    ): ?array {
        $goal = $activity->getGoal();
        $result = $this->runtimeAdapter?->runJson(
            'memory',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($activity, $attempt),
            CoachRuntimeAssistantAdapter::metaForGoal($goal) + [
                'coach_activity_id' => (string) $activity->getId(),
                'coach_attempt_id' => (string) $attempt->getId(),
            ]
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->logger?->warning('Coach runtime memory card generation failed.', [
                'activity_id' => (string) $activity->getId(),
                'attempt_id' => (string) $attempt->getId(),
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        try {
            return $this->validate($result->payload() ?? []);
        } catch (Throwable $th) {
            $this->logger?->warning('Coach runtime memory card contract rejected.', [
                'activity_id' => (string) $activity->getId(),
                'attempt_id' => (string) $attempt->getId(),
                'error' => $th::class,
                'message' => $th->getMessage(),
            ]);

            return null;
        }
    }

    private function toPrompt(
        LearningActivityEntity $activity,
        LearningActivityAttemptEntity $attempt
    ): string {
        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'attempt_id' => (string) $attempt->getId(),
            'goal' => [
                'id' => (string) $activity->getGoal()->getId(),
                'title' => $activity->getGoal()->getTitle(),
                'goal_type' => $activity->getGoal()->getGoalType()->value,
                'coach_type' => $activity->getGoal()->getCoachType()->value,
            ],
            'activity' => [
                'id' => (string) $activity->getId(),
                'type' => $activity->getType()->value,
                'title' => $activity->getTitle(),
                'instruction' => $activity->getInstruction(),
                'payload' => $activity->getPayload(),
            ],
            'attempt' => [
                'score' => $attempt->getScore(),
                'verdict' => $attempt->getVerdict()->value,
                'answer_text' => $attempt->getAnswerText(),
                'answer_json' => $attempt->getAnswerJson(),
                'evaluation' => $attempt->getEvaluationJson(),
            ],
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return <<<PROMPT
You are Avatawork's professional spaced-repetition designer.

Create one memory card from the user's real attempt and its AI evaluation.

Return JSON only matching memory_card.v1:
- schema_version: "memory_card.v1"
- front: a precise recall question, not a title and not generic advice
- back: the corrected professional reflex, phrase, rule, or decision pattern to memorize
- context: the real work situation in one short sentence
- difficulty: hard, normal, or easy

Rules:
- The card must help the learner remember the missing skill shown by the attempt.
- Use the evaluation issue and corrected answer, but rewrite them into a useful learning object.
- Do not create a static template, a summary, or a lesson description.
- Do not expose hidden scoring rules.
- Prefer concrete professional wording over encouragement.
- Keep front under 180 characters, back under 360 characters, context under 220 characters.

Input:
{$json}
PROMPT;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{front:string,back:string,context:string,difficulty:string}
     */
    private function validate(array $payload): array
    {
        if (($payload['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new \InvalidArgumentException('schema_version is invalid.');
        }

        $difficulty = $this->string($payload, 'difficulty', 20);
        if (!in_array($difficulty, ['hard', 'normal', 'easy'], true)) {
            throw new \InvalidArgumentException('difficulty is invalid.');
        }

        return [
            'front' => $this->string($payload, 'front', 180),
            'back' => $this->string($payload, 'back', 360),
            'context' => $this->string($payload, 'context', 220),
            'difficulty' => $difficulty,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function string(array $payload, string $key, int $maxLength): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('%s must be a non-empty string.', $key));
        }

        $value = trim(preg_replace('/\s+/', ' ', $value) ?: $value);

        return strlen($value) <= $maxLength
            ? $value
            : rtrim(substr($value, 0, $maxLength - 1)) . '...';
    }

}
