<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Psr\Log\LoggerInterface;
use Throwable;

class LearningSessionContentGenerator
{
    public function __construct(
        private LearningSessionContractValidator $validator,
        private ?LoggerInterface $logger = null,
        private ?LearningSessionContractRepairer $contractRepairer = null,
        private ?CoachRuntimeAssistantAdapter $runtimeAdapter = null
    ) {
    }

    private ?CoachGenerationReason $lastFailureReason = null;

    private ?string $lastFailureMessage = null;

    public function lastFailureReason(): ?CoachGenerationReason
    {
        return $this->lastFailureReason;
    }

    public function lastFailureMessage(): ?string
    {
        return $this->lastFailureMessage;
    }

    /**
     * @param array<string,mixed> $plan
     * @return null|array<string,mixed>
     */
    public function generate(array $plan, ?LearningGoalEntity $goal = null): ?array
    {
        $this->lastFailureReason = null;
        $this->lastFailureMessage = null;

        if (($plan['source_snippets'] ?? []) === []) {
            $this->lastFailureReason = CoachGenerationReason::INSUFFICIENT_SOURCES;
            $this->lastFailureMessage = 'Learning session plan has no source snippets.';
            return null;
        }

        if (!$goal instanceof LearningGoalEntity) {
            $this->lastFailureReason = CoachGenerationReason::COACH_RUNTIME_MISSING;
            $this->lastFailureMessage = 'Coach runtime session generator requires a learning goal.';
            $this->logger?->warning('Coach runtime session generator was called without a learning goal.', [
                'goal_id' => $plan['goal_id'] ?? null,
                'coach_type' => $plan['coach_type'] ?? null,
            ]);

            return null;
        }

        if ($this->runtimeAdapter === null) {
            $this->lastFailureReason = CoachGenerationReason::COACH_RUNTIME_MISSING;
            $this->lastFailureMessage = 'Coach runtime assistant adapter is missing.';
            $this->logger?->warning('Coach runtime session adapter is missing.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $plan['coach_type'] ?? null,
            ]);

            return null;
        }

        return $this->generateWithRuntime($plan, $goal);
    }

    /**
     * @param array<string,mixed> $plan
     * @return null|array<string,mixed>
     */
    private function generateWithRuntime(array $plan, LearningGoalEntity $goal): ?array
    {
        $result = $this->runtimeAdapter?->runJson(
            'session',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($plan),
            CoachRuntimeAssistantAdapter::metaForGoal($goal)
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->lastFailureReason = $this->reasonFromRuntimeStatus($result?->status());
            $this->lastFailureMessage = $result?->message() ?: 'Coach runtime session generator failed.';
            $this->logger?->warning('Coach runtime session generator failed.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $plan['coach_type'] ?? null,
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        try {
            $decoded = ($this->contractRepairer ?? new LearningSessionContractRepairer())->repair($result->payload() ?? [], $plan);

            return $this->validator->validate($decoded);
        } catch (Throwable $th) {
            $this->lastFailureReason = CoachGenerationReason::INVALID_CONTRACT;
            $this->lastFailureMessage = $th->getMessage();
            $this->logger?->warning('Coach runtime session contract rejected.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $plan['coach_type'] ?? null,
                'error' => $th::class,
                'message' => $th->getMessage(),
            ]);

            return null;
        }
    }

    private function reasonFromRuntimeStatus(?string $status): CoachGenerationReason
    {
        return match ($status) {
            CoachRuntimeAssistantResult::INVALID_CONTRACT => CoachGenerationReason::INVALID_CONTRACT,
            CoachRuntimeAssistantResult::COACH_RUNTIME_MISSING => CoachGenerationReason::COACH_RUNTIME_MISSING,
            CoachRuntimeAssistantResult::COACH_RUNTIME_DISABLED => CoachGenerationReason::COACH_RUNTIME_DISABLED,
            default => CoachGenerationReason::PROVIDER_UNAVAILABLE,
        };
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function toPrompt(array $plan): string
    {
        $json = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $interactionTypes = implode(', ', LearningInteractionContract::TYPES);
        $preferredInteractions = implode(', ', LearningInteractionContract::preferredForCoach(
            (string) ($plan['coach_type'] ?? '')
        ));

        return <<<PROMPT
You are Avatawork's adaptive professional learning engine.

Create one complete learning_session.v2 JSON object from this pedagogical plan.

Return raw JSON only — no markdown fences, no commentary.

Required output schema (exact field names, all required unless noted):
{
  "schema_version": "learning_session.v2",
  "title": "non-empty string, specific to this session",
  "goal_type": "copy exactly from the plan",
  "coach_type": "copy exactly from the plan",
  "pedagogical_goal": "non-empty string",
  "domain_context": "non-empty string",
  "business_context": "string, may be empty",
  "difficulty": "copy exactly from the plan",
  "estimated_duration_minutes": <integer between 1 and 90>,
  "mastery_targets": [
    {"id": "string", "label": "string", "success_criteria": ["non-empty string", "..."]}
  ],
  "activities": [
    {
      "id": "unique string",
      "type": "one of the plan's activity_types",
      "title": "non-empty string",
      "instruction": "non-empty string addressed to the learner",
      "interaction_type": "one of: {$interactionTypes}",
      "interaction_payload": <object matching the interaction_type schema below>,
      "interaction_mode": "copy of interaction_type",
      "payload": {
        "evidence_ids": ["one or more evidence_id values copied from the plan"],
        "situation": "concrete work situation, reusing the exact vocabulary of the plan's source material",
        "expected_output": "what the learner must produce, stated precisely",
        "...": "any extra material: source_text, question, options, message, steps..."
      },
      "hidden_rubric": {"criteria": ["..."], "minimum_quality_bar": "...", "reject_if": ["..."]},
      "position": <unique integer starting at 1>
    }
  ],
  "memory_seed": [
    {"front": "string", "back": "string", "context": "string"}
  ]
}

Interaction payload schemas (interaction_payload must match its interaction_type exactly):
- free_text: {"placeholder": "...", "min_length": 20, "max_length": 1200, "supporting_points": ["..."]}
- multiple_choice: {"question": "...", "options": [{"id": "a", "label": "..."}, ...], "allow_explanation": true|false} — at least 2 options
- checkbox_list: {"question": "...", "options": [{"id": "...", "label": "..."}, ...], "min_selected": 1} — at least 2 options
- drag_sort: {"instruction": "...", "items": [{"id": "...", "label": "..."}, ...]} — at least 2 items
- matching_cards: {"left": [{"id": "...", "label": "..."}], "right": [{"id": "...", "label": "..."}]} — same number of left and right cards
- decision_matrix: {"items": [{"id": "...", "label": "..."}], "axes": [{"id": "...", "label": "...", "scale": 5}]}
- voice_answer: {"prompt": "...", "transcript_enabled": true, "text_fallback": true, "max_duration_seconds": 90}
- listen_repeat: {"text_to_speak": "...", "locale": "en-US", "repeat_prompt": "...", "transcript_enabled": true, "text_fallback": true}
- conversation_roleplay: {"scenario": "...", "assistant_role": "...", "user_role": "...", "opening_message": "...", "max_turns": 6, "voice_enabled": true, "text_enabled": true}

Interaction rules:
- Every activity must declare a concrete interaction: no passive reading activities.
- Choose the interaction_type that best trains the activity's skill; preferred types for this coach: {$preferredInteractions}.
- Do not default to free_text everywhere: a session must use at least two different interaction_type values and must never contain only free_text.
- Build all interaction_payload content (options, items, cards, axes, scenario...) from the plan's source material — never invent business data.
- Voice interactions (voice_answer, listen_repeat, conversation_roleplay) must always set text_fallback to true (and text_enabled to true for roleplay): the learner must never be blocked when audio is unavailable.

Hard rules:
- Use the provided goal_type, coach_type, difficulty, mastery_targets, and activity_types.
- Ground every activity in the plan's source material: concrete, specific, reusable in the learner's real work.
- Create exactly one activity for each value in plan.activity_types, in the same order.
- Create at least three activities and include final_assessment as the last activity whenever it appears in the plan activity_types.
- Every activity payload must include evidence_ids copied exactly from the plan evidence_ids.
- Every activity payload must include a concrete situation and expected_output.
- Each hidden_rubric must include criteria, minimum_quality_bar, and reject_if rules.
- Write titles and instructions in French with full accents (é, è, à, ç, ê, î, ô, û…); exercise material may use the target language when the coach teaches a language.
- Do not produce static templates, summaries, or generic advice.
- Do not mix goals or use unauthorized context.
- Never invent evidence_ids and never use an evidence_id not listed in the plan.
- If the plan contains evidence, every activity must cite at least one evidence_id and reuse concrete vocabulary from the matching source snippet.
- If quality_feedback is present, fix exactly that rejection without relaxing the quality rules.
- For non-language coaches, do not create translation drills.
- For diagnostic_probe activities: present a REAL concrete work situation from the source material (a real email, a client scenario, a blocked project, a decision…). The instruction must ask the learner to react or produce something. NEVER write meta-instructions about "calibration", "assessment", or "your level". The diagnostic purpose is hidden — the learner must not see it.
- Activity titles must be short, concrete, and specific (e.g. "Email client bloqué", "Réunion sans ordre du jour") — not generic labels like "Diagnostic probe", "Activity 1", or any English term.

Pedagogical plan:
{$json}
PROMPT;
    }

}
