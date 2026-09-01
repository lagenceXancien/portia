<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningCoachType;
use Progression\Domain\ValueObjects\LearningGoalTypeCode;
use Progression\Domain\ValueObjects\LearningSessionDifficulty;

class LearningSessionContractValidator
{
    public const SCHEMA_VERSION = 'learning_session.v2';

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function validate(array $payload): array
    {
        $this->assertEquals($payload, 'schema_version', self::SCHEMA_VERSION);

        $goalType = $this->goalType($this->requiredString($payload, 'goal_type'));
        $coachType = $this->coachType($this->requiredString($payload, 'coach_type'));
        $expectedCoachType = LearningCoachType::fromGoalTypeCode($goalType);

        if ($coachType !== $expectedCoachType) {
            throw new InvalidArgumentException(sprintf(
                'coach_type must be "%s" for goal_type "%s".',
                $expectedCoachType->value,
                $goalType->value
            ));
        }

        $difficulty = LearningSessionDifficulty::tryFrom($this->requiredString($payload, 'difficulty'));

        if (!$difficulty instanceof LearningSessionDifficulty) {
            throw new InvalidArgumentException('difficulty is not supported.');
        }

        $normalized = [
            'schema_version' => self::SCHEMA_VERSION,
            'title' => $this->requiredString($payload, 'title'),
            'goal_type' => $goalType->value,
            'coach_type' => $coachType->value,
            'pedagogical_goal' => $this->requiredString($payload, 'pedagogical_goal'),
            'domain_context' => $this->requiredString($payload, 'domain_context'),
            'business_context' => $this->string($payload, 'business_context'),
            'difficulty' => $difficulty->value,
            'estimated_duration_minutes' => $this->intRange($payload, 'estimated_duration_minutes', 1, 90),
            'mastery_targets' => $this->masteryTargets($payload['mastery_targets'] ?? null),
            'activities' => $this->activities($payload['activities'] ?? null, $coachType),
            'memory_seed' => $this->memorySeed($payload['memory_seed'] ?? []),
        ];

        return $normalized;
    }

    /**
     * @return array<int,array{id:string,label:string,success_criteria:array<int,string>}>
     */
    private function masteryTargets(mixed $targets): array
    {
        if (!is_array($targets) || $targets === []) {
            throw new InvalidArgumentException('mastery_targets must be a non-empty array.');
        }

        return array_values(array_map(function (mixed $target): array {
            if (!is_array($target)) {
                throw new InvalidArgumentException('mastery_targets items must be objects.');
            }

            $criteria = $target['success_criteria'] ?? null;

            if (!is_array($criteria) || $criteria === []) {
                throw new InvalidArgumentException('mastery_targets success_criteria must be a non-empty array.');
            }

            return [
                'id' => $this->requiredString($target, 'id'),
                'label' => $this->requiredString($target, 'label'),
                'success_criteria' => $this->stringList($criteria, 'mastery_targets.success_criteria'),
            ];
        }, $targets));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function activities(mixed $activities, LearningCoachType $coachType): array
    {
        if (!is_array($activities) || $activities === []) {
            throw new InvalidArgumentException('activities must be a non-empty array.');
        }

        $positions = [];

        return array_values(array_map(function (mixed $activity) use ($coachType, &$positions): array {
            if (!is_array($activity)) {
                throw new InvalidArgumentException('activities items must be objects.');
            }

            $type = LearningActivityType::tryFrom($this->requiredString($activity, 'type'));

            if (!$type instanceof LearningActivityType) {
                throw new InvalidArgumentException('activity type is not supported.');
            }

            if (!$type->isAllowedForCoach($coachType)) {
                throw new InvalidArgumentException(sprintf(
                    'activity type "%s" is not allowed for coach_type "%s".',
                    $type->value,
                    $coachType->value
                ));
            }

            $position = $this->intRange($activity, 'position', 1, 100);

            if (isset($positions[$position])) {
                throw new InvalidArgumentException('activity positions must be unique.');
            }

            $positions[$position] = true;

            $payload = $activity['payload'] ?? [];
            $hiddenRubric = $activity['hidden_rubric'] ?? [];
            $interactionPayload = $activity['interaction_payload'] ?? [];

            if (!is_array($payload)) {
                throw new InvalidArgumentException('activity payload must be an object.');
            }

            if (!is_array($interactionPayload)) {
                throw new InvalidArgumentException('activity interaction_payload must be an object.');
            }

            if (!is_array($hiddenRubric) || $hiddenRubric === []) {
                throw new InvalidArgumentException('activity hidden_rubric must be a non-empty object.');
            }

            $interactionType = $this->string($activity, 'interaction_type');

            return [
                'id' => $this->requiredString($activity, 'id'),
                'type' => $type->value,
                'title' => $this->requiredString($activity, 'title'),
                'instruction' => $this->requiredString($activity, 'instruction'),
                'interaction_mode' => $interactionType !== ''
                    ? $interactionType
                    : $this->requiredString($activity, 'interaction_mode'),
                'interaction_type' => $interactionType,
                'interaction_payload' => $interactionPayload,
                'payload' => $payload,
                'hidden_rubric' => $hiddenRubric,
                'position' => $position,
            ];
        }, $activities));
    }

    /**
     * @return array<int,array{front:string,back:string,context:string}>
     */
    private function memorySeed(mixed $cards): array
    {
        if (!is_array($cards)) {
            throw new InvalidArgumentException('memory_seed must be an array.');
        }

        return array_values(array_map(function (mixed $card): array {
            if (!is_array($card)) {
                throw new InvalidArgumentException('memory_seed items must be objects.');
            }

            return [
                'front' => $this->requiredString($card, 'front'),
                'back' => $this->requiredString($card, 'back'),
                'context' => $this->string($card, 'context'),
            ];
        }, $cards));
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty string.', $key));
        }

        return trim($value);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? '';

        if ($value === null) {
            return '';
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a string.', $key));
        }

        return trim($value);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function intRange(array $payload, string $key, int $min, int $max): int
    {
        $value = $payload[$key] ?? null;

        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('%s must be an integer between %d and %d.', $key, $min, $max));
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function assertEquals(array $payload, string $key, string $expected): void
    {
        if (($payload[$key] ?? null) !== $expected) {
            throw new InvalidArgumentException(sprintf('%s must be "%s".', $key, $expected));
        }
    }

    private function goalType(string $value): LearningGoalTypeCode
    {
        $goalType = LearningGoalTypeCode::tryFromCode($value);

        if (!$goalType instanceof LearningGoalTypeCode) {
            throw new InvalidArgumentException('goal_type is not supported.');
        }

        return $goalType;
    }

    private function coachType(string $value): LearningCoachType
    {
        $coachType = LearningCoachType::tryFrom($value);

        if (!$coachType instanceof LearningCoachType) {
            throw new InvalidArgumentException('coach_type is not supported.');
        }

        return $coachType;
    }

    /**
     * @param array<mixed> $values
     * @return array<int,string>
     */
    private function stringList(array $values, string $path): array
    {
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
