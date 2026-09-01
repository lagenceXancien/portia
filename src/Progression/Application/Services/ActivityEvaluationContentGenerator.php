<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Psr\Log\LoggerInterface;
use Throwable;

class ActivityEvaluationContentGenerator
{
    public function __construct(
        private ActivityEvaluationContractValidator $validator,
        private ?LoggerInterface $logger = null,
        private ?CoachRuntimeAssistantAdapter $runtimeAdapter = null
    ) {
    }

    /**
     * @return null|array<string,mixed>
     */
    public function generate(
        LearningActivityEntity $activity,
        LearningActivityAttemptEntity $attempt
    ): ?array {
        if ($this->runtimeAdapter === null) {
            $this->logger?->warning('Coach runtime evaluation adapter is missing.', [
                'activity_id' => (string) $activity->getId(),
                'activity_type' => $activity->getType()->value,
                'attempt_id' => (string) $attempt->getId(),
            ]);

            return null;
        }

        return $this->generateWithRuntime($activity, $attempt);
    }

    /**
     * @return null|array<string,mixed>
     */
    private function generateWithRuntime(
        LearningActivityEntity $activity,
        LearningActivityAttemptEntity $attempt
    ): ?array {
        $goal = $activity->getGoal();
        $result = $this->runtimeAdapter?->runJson(
            'evaluation',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($activity, $attempt),
            CoachRuntimeAssistantAdapter::metaForGoal($goal) + [
                'coach_activity_id' => (string) $activity->getId(),
                'coach_attempt_id' => (string) $attempt->getId(),
            ]
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->logger?->warning('Coach runtime evaluation failed.', [
                'activity_id' => (string) $activity->getId(),
                'attempt_id' => (string) $attempt->getId(),
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        try {
            return $this->validator->validate($result->payload() ?? []);
        } catch (Throwable $th) {
            $this->logger?->warning('Coach runtime evaluation contract rejected.', [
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
            'schema_version' => ActivityEvaluationContractValidator::SCHEMA_VERSION,
            'attempt_id' => (string) $attempt->getId(),
            'goal' => [
                'id' => (string) $activity->getGoal()->getId(),
                'title' => $activity->getGoal()->getTitle(),
                'goal_type' => $activity->getGoal()->getGoalType()->value,
                'coach_type' => $activity->getGoal()->getCoachType()->value,
            ],
            'session' => [
                'id' => (string) $activity->getSession()->getId(),
                'mastery_targets' => $this->masteryTargets($activity),
            ],
            'activity' => [
                'id' => (string) $activity->getId(),
                'type' => $activity->getType()->value,
                'title' => $activity->getTitle(),
                'instruction' => $activity->getInstruction(),
                'payload' => $activity->getPayload(),
                'hidden_rubric' => $activity->getHiddenRubric(),
            ],
            'attempt' => [
                'answer_text' => $attempt->getAnswerText(),
                'answer_json' => $attempt->getAnswerJson(),
            ],
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return <<<PROMPT
You are Avatawork's strict activity evaluator.

Evaluate the user's answer coldly against the hidden rubric.

Return raw JSON only — no markdown fences, no commentary.

Required output schema (exact field names and allowed values):
{
  "schema_version": "activity_evaluation.v1",
  "attempt_id": "copy exactly from the input",
  "score": <integer between 0 and 100>,
  "verdict": "pass" | "retry" | "remediate" | "fail",
  "mastery_delta": {
    "target_id": "one of session.mastery_targets[].id",
    "change": <number between -1 and 1>
  },
  "strengths": ["non-empty string", "..."],
  "issues": [
    {
      "type": "tone" | "grammar" | "clarity" | "context" | "strategy" | "accuracy" | "method" | "judgment" | "prioritization" | "business_relevance" | "execution_quality",
      "severity": "low" | "medium" | "high",
      "evidence": "verbatim excerpt from the submitted answer",
      "explanation": "non-empty string"
    }
  ],
  "corrected_answer": "string",
  "why_it_is_better": "non-empty string, at least one full sentence",
  "next_step": {
    "action": "continue" | "retry" | "remediate" | "increase_difficulty" | "create_memory_card",
    "reason": "non-empty string"
  }
}

Consistency rules (the evaluation is rejected if violated):
- A score of 70 or more requires verdict "pass"; a score below 70 forbids "pass".
- Verdict "pass": next_step.action must be "continue", "increase_difficulty" or "create_memory_card"; no issue may have severity "high"; mastery_delta.change must be >= 0.
- Non-pass verdicts: next_step.action must be "retry" or "remediate"; include at least one issue whose evidence quotes the submitted answer; corrected_answer must be at least 12 characters, concretely better and different from the submitted answer, and must reuse the activity's vocabulary.
- A score below 45 forbids a positive mastery_delta.change.

Rules:
- Be specific and professional.
- attempt.answer_json may contain structured interaction answers (selected_option_ids, ordered_item_ids, matches, matrix_scores, transcript, conversation_turns, explanation): evaluate them against activity.payload.interaction_payload (options, items, cards, axes, scenario) exactly as you would a written answer, and quote the relevant selections as evidence.
- For voice transcripts, evaluate the transcript text; ignore audio quality.
- Write user-facing text (explanations, corrected_answer, why_it_is_better, reason) in French; corrected answers may use the target language when the coach teaches a language.
- Use evidence from the answer.
- Set mastery_delta.target_id to one of session.mastery_targets.id when mastery targets are provided.
- Penalize vague, generic, or non-actionable answers.
- Do not praise weak answers.
- Never use corrected_answer as a generic lesson summary or as a copy of the user's answer.
- Do not reveal hidden rubric internals beyond useful feedback.

Evaluation input:
{$json}
PROMPT;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function masteryTargets(LearningActivityEntity $activity): array
    {
        $targets = $activity->getSession()->getContent()['mastery_targets'] ?? [];

        if (!is_array($targets)) {
            return [];
        }

        return array_values(array_filter(array_map(static function (mixed $target): ?array {
            if (!is_array($target)) {
                return null;
            }

            $id = trim((string) ($target['id'] ?? ''));

            if ($id === '') {
                return null;
            }

            return [
                'id' => $id,
                'label' => trim((string) ($target['label'] ?? $id)),
                'success_criteria' => is_array($target['success_criteria'] ?? null)
                    ? array_values(array_filter(
                        array_map(static fn(mixed $item): string => trim((string) $item), $target['success_criteria']),
                        static fn(string $item): bool => $item !== ''
                    ))
                    : [],
            ];
        }, $targets)));
    }

}
