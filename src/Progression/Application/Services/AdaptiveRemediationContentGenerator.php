<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;
use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningCoachType;
use Psr\Log\LoggerInterface;
use Throwable;

class AdaptiveRemediationContentGenerator
{
    public const SCHEMA_VERSION = 'activity_remediation.v1';

    public function __construct(
        private ?LoggerInterface $logger = null,
        private ?CoachRuntimeAssistantAdapter $runtimeAdapter = null
    ) {
    }

    /**
     * @return null|array<string,mixed>
     */
    public function generateForAttempt(
        LearningActivityAttemptEntity $attempt,
        string $mode = 'remediate'
    ): ?array {
        return $this->generate(
            $attempt->getActivity(),
            [
                'mode' => $mode,
                'attempt' => [
                    'id' => (string) $attempt->getId(),
                    'answer_text' => $attempt->getAnswerText(),
                    'answer_json' => $attempt->getAnswerJson(),
                    'score' => $attempt->getScore(),
                    'verdict' => $attempt->getVerdict()?->value,
                    'evaluation' => $attempt->getEvaluationJson(),
                ],
            ]
        );
    }

    /**
     * @return null|array<string,mixed>
     */
    public function generateForRetryRequest(
        LearningActivityEntity $activity,
        ?string $reason = null
    ): ?array {
        return $this->generate(
            $activity,
            [
                'mode' => 'retry_request',
                'requested_reason' => trim((string) $reason) ?: 'Manual retry requested by learner.',
            ]
        );
    }

    /**
     * @param array<string,mixed> $context
     * @return null|array<string,mixed>
     */
    private function generate(LearningActivityEntity $activity, array $context): ?array
    {
        if ($this->runtimeAdapter === null) {
            $this->logger?->warning('Coach runtime remediation adapter is missing.', [
                'activity_id' => (string) $activity->getId(),
                'activity_type' => $activity->getType()->value,
                'mode' => (string) ($context['mode'] ?? 'unknown'),
            ]);

            return null;
        }

        return $this->generateWithRuntime($activity, $context);
    }

    /**
     * @param array<string,mixed> $context
     * @return null|array<string,mixed>
     */
    private function generateWithRuntime(LearningActivityEntity $activity, array $context): ?array
    {
        $goal = $activity->getGoal();
        $result = $this->runtimeAdapter?->runJson(
            'remediation',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($activity, $context),
            CoachRuntimeAssistantAdapter::metaForGoal($goal) + [
                'coach_activity_id' => (string) $activity->getId(),
            ]
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->logger?->warning('Coach runtime remediation failed.', [
                'activity_id' => (string) $activity->getId(),
                'mode' => (string) ($context['mode'] ?? 'unknown'),
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        try {
            return $this->validate($activity, $result->payload() ?? []);
        } catch (Throwable $th) {
            $this->logger?->warning('Coach runtime remediation contract rejected.', [
                'activity_id' => (string) $activity->getId(),
                'mode' => (string) ($context['mode'] ?? 'unknown'),
                'error' => $th::class,
                'message' => $th->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param array<string,mixed> $context
     */
    private function toPrompt(LearningActivityEntity $activity, array $context): string
    {
        $coachType = LearningCoachType::fromDomainCoachType($activity->getGoal()->getCoachType());
        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'goal' => [
                'id' => (string) $activity->getGoal()->getId(),
                'title' => $activity->getGoal()->getTitle(),
                'goal_type' => $activity->getGoal()->getGoalType()->value,
                'coach_type' => $activity->getGoal()->getCoachType()->value,
            ],
            'allowed_activity_types' => array_map(
                static fn(LearningActivityType $type): string => $type->value,
                LearningActivityType::forCoach($coachType)
            ),
            'source_activity' => [
                'id' => (string) $activity->getId(),
                'type' => $activity->getType()->value,
                'title' => $activity->getTitle(),
                'instruction' => $activity->getInstruction(),
                'interaction_mode' => $activity->getInteractionMode(),
                'payload' => $activity->getPayload(),
                'hidden_rubric' => $activity->getHiddenRubric(),
            ],
            'context' => $context,
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return <<<PROMPT
You are Avatawork's adaptive remediation coach.

Create one targeted learning activity that fixes the learner's real weakness.

Return JSON only matching activity_remediation.v1:
- schema_version: "activity_remediation.v1"
- type: one value from allowed_activity_types
- title
- instruction
- interaction_mode
- payload: concrete display data for the chosen activity type
- hidden_rubric: criteria, minimum_quality_bar, reject_if

Rules:
- Do not create a static template, a summary, or generic advice.
- The new activity must be different enough from the source activity to teach or retry the detected weakness.
- For mode "retry", keep the same activity type only when the issue is medium and the original format still works.
- For mode "remediate", teach the missing skill through a concrete micro-activity before asking for a new answer.
- For mode "retry_request", regenerate a useful targeted retry from the current activity and requested reason.
- Keep all content grounded in the provided source_activity and attempt/evaluation context.
- Do not invent external business facts.
- Do not expose hidden rubric internals to the learner-facing instruction.
- hidden_rubric.reject_if must include concrete rejection rules such as generic_answer, no_context, no_next_action, wrong_tone, or wrong_method.

Input:
{$json}
PROMPT;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function validate(LearningActivityEntity $activity, array $payload): array
    {
        if (($payload['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException('schema_version is invalid.');
        }

        $coachType = LearningCoachType::fromDomainCoachType($activity->getGoal()->getCoachType());
        $type = LearningActivityType::tryFrom($this->string($payload, 'type', 80));

        if (!$type instanceof LearningActivityType || !$type->isAllowedForCoach($coachType)) {
            throw new InvalidArgumentException('activity type is not allowed for this coach.');
        }

        $activityPayload = $payload['payload'] ?? null;
        if (!is_array($activityPayload) || $activityPayload === []) {
            throw new InvalidArgumentException('payload must be a non-empty object.');
        }

        $rubric = $payload['hidden_rubric'] ?? null;
        if (!is_array($rubric) || $rubric === []) {
            throw new InvalidArgumentException('hidden_rubric must be a non-empty object.');
        }

        $criteria = $this->stringList($rubric['criteria'] ?? null, 'hidden_rubric.criteria');
        $rejectIf = $this->stringList($rubric['reject_if'] ?? null, 'hidden_rubric.reject_if');

        return [
            'type' => $type->value,
            'title' => $this->string($payload, 'title', 160),
            'instruction' => $this->string($payload, 'instruction', 900),
            'interaction_mode' => $this->string($payload, 'interaction_mode', 80),
            'payload' => $activityPayload,
            'hidden_rubric' => [
                'criteria' => $criteria,
                'minimum_quality_bar' => $this->string($rubric, 'minimum_quality_bar', 500),
                'reject_if' => $rejectIf,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function string(array $payload, string $key, int $maxLength): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty string.', $key));
        }

        $value = trim(preg_replace('/\s+/', ' ', $value) ?: $value);

        return strlen($value) <= $maxLength
            ? $value
            : rtrim(substr($value, 0, $maxLength - 1)) . '...';
    }

    /**
     * @return array<int,string>
     */
    private function stringList(mixed $values, string $path): array
    {
        if (!is_array($values) || $values === []) {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty array.', $path));
        }

        $strings = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException(sprintf('%s must contain only non-empty strings.', $path));
            }

            $strings[] = trim($value);
        }

        return $strings;
    }

}
