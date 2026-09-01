<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningSessionDifficulty;
use Psr\Log\LoggerInterface;
use Throwable;

class PedagogicalPlanContentGenerator
{
    public function __construct(
        private ?LoggerInterface $logger = null,
        private ?PedagogicalPlanQualityGate $qualityGate = null,
        private ?PedagogicalPlanRepairer $repairer = null,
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
     * @param array<string,mixed> $planningContext
     * @return null|array<string,mixed>
     */
    public function generate(array $planningContext, ?LearningGoalEntity $goal = null): ?array
    {
        $this->lastFailureReason = null;
        $this->lastFailureMessage = null;

        if (!$goal instanceof LearningGoalEntity) {
            $this->lastFailureReason = CoachGenerationReason::COACH_RUNTIME_MISSING;
            $this->lastFailureMessage = 'Coach runtime planner requires a learning goal.';
            $this->logger?->warning('Coach runtime planner was called without a learning goal.', [
                'goal_id' => $planningContext['goal_id'] ?? null,
                'coach_type' => $planningContext['coach_type'] ?? null,
            ]);

            return null;
        }

        if ($this->runtimeAdapter === null) {
            $this->lastFailureReason = CoachGenerationReason::COACH_RUNTIME_MISSING;
            $this->lastFailureMessage = 'Coach runtime assistant adapter is missing.';
            $this->logger?->warning('Coach runtime planner adapter is missing.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $planningContext['coach_type'] ?? null,
            ]);

            return null;
        }

        return $this->generateWithRuntime($planningContext, $goal);
    }

    /**
     * @param array<string,mixed> $planningContext
     * @return null|array<string,mixed>
     */
    private function generateWithRuntime(array $planningContext, LearningGoalEntity $goal): ?array
    {
        $result = $this->runtimeAdapter?->runJson(
            'planner',
            $goal->getWorkspace(),
            $goal->getUser(),
            $this->toPrompt($planningContext),
            CoachRuntimeAssistantAdapter::metaForGoal($goal)
        );

        if (!$result instanceof CoachRuntimeAssistantResult || !$result->isSuccess()) {
            $this->lastFailureReason = $this->reasonFromRuntimeStatus($result?->status());
            $this->lastFailureMessage = $result?->message() ?: 'Coach runtime planner failed.';
            $this->logger?->warning('Coach runtime planner failed.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $planningContext['coach_type'] ?? null,
                'status' => $result?->status(),
                'message' => $result?->message(),
            ]);

            return null;
        }

        try {
            $validated = $this->validate($planningContext, $result->payload() ?? []);
            $validated = $this->repairPlan($validated, $planningContext);

            try {
                ($this->qualityGate ?? new PedagogicalPlanQualityGate())->assertAcceptable($validated, $planningContext);
            } catch (InvalidArgumentException $th) {
                $repaired = $this->repairPlan($validated, $planningContext, $th->getMessage());
                ($this->qualityGate ?? new PedagogicalPlanQualityGate())->assertAcceptable($repaired, $planningContext);
                $validated = $repaired;
            }

            return $validated;
        } catch (InvalidArgumentException $th) {
            $this->lastFailureReason = CoachGenerationReason::QUALITY_REJECTED;
            $this->lastFailureMessage = $th->getMessage();
            $this->logger?->warning('Coach runtime planner output rejected.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $planningContext['coach_type'] ?? null,
                'reason' => $th->getMessage(),
            ]);

            return null;
        } catch (Throwable $th) {
            $this->lastFailureReason = CoachGenerationReason::INVALID_CONTRACT;
            $this->lastFailureMessage = $th->getMessage();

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
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function repairPlan(array $plan, array $context, ?string $failureMessage = null): array
    {
        return ($this->repairer ?? new PedagogicalPlanRepairer())->repair($plan, $context, $failureMessage);
    }

    /**
     * @param array<string,mixed> $planningContext
     */
    private function toPrompt(array $planningContext): string
    {
        $json = json_encode($planningContext, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return <<<PROMPT
You are Avatawork's pedagogical planner.

Design the learning plan before activity generation.

Return JSON only with:
- schema_version: "learning_session.v2"
- difficulty
- estimated_duration_minutes
- pedagogical_goal
- domain_context
- business_context
- evidence_ids: array of evidence_id values used by the plan
- mastery_targets: id, label, success_criteria
- activity_types: ordered activity type values
- rules: strict generation rules for the lesson generator

Hard rules:
- Do not output a static script or a generic course path.
- Choose the sequence from the learner goal, authorized source snippets, level, feedback, and coach domain.
- activity_types must use only allowed_activity_types from the input.
- End the sequence with final_assessment.
- Include diagnostic or calibration before practice unless feedback explicitly shows stable mastery.
- Do not use translation_drill for non-language coaches.
- mastery_targets must be domain-specific and evaluable.
- Keep the plan for this single goal only.
- Do not invent external facts beyond the authorized source snippets.
- Use only evidence_id values from the input evidence list.
- business_context must cite at least one selected evidence_id when evidence exists and reuse at least one concrete keyword from that evidence excerpt.
- evidence_ids must contain only ids copied exactly from the input evidence list.
- rules must explicitly tell the lesson generator to anchor every activity in selected evidence_ids and reject generic answers.
- Choose activity_types whose material supports concrete interactions (choices, sorting, matching, decision scoring, roleplay): every activity will be rendered as an interactive exercise, never as passive reading, and a session must mix at least two different interaction formats.
- If quality_feedback is present, fix exactly that rejection without relaxing the rules.

Planning input:
{$json}
PROMPT;
    }

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function validate(array $context, array $payload): array
    {
        if (($payload['schema_version'] ?? null) !== LearningSessionContractValidator::SCHEMA_VERSION) {
            throw new InvalidArgumentException('schema_version is invalid.');
        }

        $difficulty = LearningSessionDifficulty::tryFrom($this->string($payload, 'difficulty', 40));
        if (!$difficulty instanceof LearningSessionDifficulty) {
            throw new InvalidArgumentException('difficulty is invalid.');
        }

        $activityTypes = $this->activityTypes($context, $payload['activity_types'] ?? null);
        $masteryTargets = $this->masteryTargets($payload['mastery_targets'] ?? null);
        $rules = $this->stringList($payload['rules'] ?? null, 'rules');
        $evidenceIds = $this->evidenceIds($context, $payload['evidence_ids'] ?? []);

        return [
            'schema_version' => LearningSessionContractValidator::SCHEMA_VERSION,
            'goal_id' => (string) ($context['goal_id'] ?? ''),
            'goal_title' => (string) ($context['goal_title'] ?? ''),
            'goal_type' => (string) ($context['goal_type'] ?? ''),
            'coach_type' => (string) ($context['coach_type'] ?? ''),
            'difficulty' => $difficulty->value,
            'estimated_duration_minutes' => max(6, min(24, (int) ($payload['estimated_duration_minutes'] ?? 8))),
            'pedagogical_goal' => $this->string($payload, 'pedagogical_goal', 500),
            'domain_context' => $this->string($payload, 'domain_context', 300),
            'business_context' => $this->string($payload, 'business_context', 900),
            'evidence_ids' => $evidenceIds,
            'mastery_targets' => $masteryTargets,
            'activity_types' => $activityTypes,
            'allowed_activity_types' => $this->stringList($context['allowed_activity_types'] ?? null, 'allowed_activity_types'),
            'source_snippets' => $this->stringList($context['source_snippets'] ?? [], 'source_snippets', allowEmpty: true),
            'evidence' => is_array($context['evidence'] ?? null) ? $context['evidence'] : [],
            'feedback_context' => is_array($context['feedback_context'] ?? null) ? $context['feedback_context'] : [],
            'rules' => $rules,
            'plan_source' => 'ai',
            'plan_quality_status' => 'ai_validated',
        ];
    }

    /**
     * @param array<string,mixed> $context
     * @return list<string>
     */
    private function evidenceIds(array $context, mixed $values): array
    {
        $available = [];
        if (is_array($context['evidence_ids'] ?? null)) {
            $available = $this->stringList($context['evidence_ids'], 'evidence_ids', allowEmpty: true);
        }

        if ($available === [] && is_array($context['evidence'] ?? null)) {
            foreach ($context['evidence'] as $item) {
                if (is_array($item) && is_string($item['evidence_id'] ?? null) && trim($item['evidence_id']) !== '') {
                    $available[] = trim($item['evidence_id']);
                }
            }
        }

        if ($available === []) {
            return [];
        }

        $ids = $this->stringList($values, 'evidence_ids', true);
        $availableLookup = array_fill_keys($available, true);

        foreach ($ids as $id) {
            if (!isset($availableLookup[$id])) {
                throw new InvalidArgumentException(sprintf('evidence_id "%s" is not authorized.', $id));
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string,mixed> $context
     * @return array<int,string>
     */
    private function activityTypes(array $context, mixed $values): array
    {
        $allowed = $this->stringList($context['allowed_activity_types'] ?? null, 'allowed_activity_types');
        $allowedLookup = array_fill_keys($allowed, true);
        $types = [];

        foreach ($this->stringList($values, 'activity_types') as $value) {
            if (!isset($allowedLookup[$value])) {
                throw new InvalidArgumentException(sprintf('activity type "%s" is not allowed.', $value));
            }

            $type = LearningActivityType::tryFrom($value);
            if (!$type instanceof LearningActivityType) {
                throw new InvalidArgumentException(sprintf('activity type "%s" is invalid.', $value));
            }

            if (!in_array($value, $types, true)) {
                $types[] = $value;
            }
        }

        $types = array_values(array_filter($types, static fn(string $type): bool => $type !== LearningActivityType::FINAL_ASSESSMENT->value));
        $types[] = LearningActivityType::FINAL_ASSESSMENT->value;

        if (count($types) < 3) {
            throw new InvalidArgumentException('activity_types must contain at least three activities.');
        }

        return $types;
    }

    /**
     * @return array<int,array{id:string,label:string,success_criteria:array<int,string>}>
     */
    private function masteryTargets(mixed $values): array
    {
        if (!is_array($values) || $values === []) {
            throw new InvalidArgumentException('mastery_targets must be a non-empty array.');
        }

        $targets = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new InvalidArgumentException('mastery_targets must contain objects.');
            }

            $criteria = $this->stringList($value['success_criteria'] ?? null, 'mastery_targets.success_criteria');
            $targets[] = [
                'id' => $this->string($value, 'id', 120),
                'label' => $this->string($value, 'label', 160),
                'success_criteria' => $criteria,
            ];
        }

        return $targets;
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
    private function stringList(mixed $values, string $path, bool $allowEmpty = false): array
    {
        if (!is_array($values)) {
            throw new InvalidArgumentException(sprintf('%s must be an array.', $path));
        }

        $strings = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException(sprintf('%s must contain only non-empty strings.', $path));
            }

            $strings[] = trim($value);
        }

        if (!$allowEmpty && $strings === []) {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $path));
        }

        return $strings;
    }

}
