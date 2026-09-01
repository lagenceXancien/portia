<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use InvalidArgumentException;
use Progression\Domain\ValueObjects\LearningEvaluationIssueType;
use Progression\Domain\ValueObjects\LearningEvaluationNextAction;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;

class ActivityEvaluationContractValidator
{
    public const SCHEMA_VERSION = 'activity_evaluation.v1';

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function validate(array $payload): array
    {
        $this->assertEquals($payload, 'schema_version', self::SCHEMA_VERSION);

        $verdict = LearningEvaluationVerdict::tryFrom($this->requiredString($payload, 'verdict'));

        if (!$verdict instanceof LearningEvaluationVerdict) {
            throw new InvalidArgumentException('verdict is not supported.');
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'attempt_id' => $this->requiredString($payload, 'attempt_id'),
            'score' => $this->intRange($payload, 'score', 0, 100),
            'verdict' => $verdict->value,
            'mastery_delta' => $this->masteryDelta($payload['mastery_delta'] ?? null),
            'strengths' => $this->stringList($payload['strengths'] ?? [], 'strengths'),
            'issues' => $this->issues($payload['issues'] ?? []),
            'corrected_answer' => $this->string($payload, 'corrected_answer'),
            'why_it_is_better' => $this->string($payload, 'why_it_is_better'),
            'next_step' => $this->nextStep($payload['next_step'] ?? null),
        ];
    }

    /**
     * @return array{target_id:string,change:float}
     */
    private function masteryDelta(mixed $delta): array
    {
        if (!is_array($delta)) {
            throw new InvalidArgumentException('mastery_delta must be an object.');
        }

        $change = $delta['change'] ?? null;

        if (!is_int($change) && !is_float($change)) {
            throw new InvalidArgumentException('mastery_delta.change must be numeric.');
        }

        if ($change < -1 || $change > 1) {
            throw new InvalidArgumentException('mastery_delta.change must be between -1 and 1.');
        }

        return [
            'target_id' => $this->requiredString($delta, 'target_id'),
            'change' => (float) $change,
        ];
    }

    /**
     * @return array<int,array{type:string,severity:string,evidence:string,explanation:string}>
     */
    private function issues(mixed $issues): array
    {
        if (!is_array($issues)) {
            throw new InvalidArgumentException('issues must be an array.');
        }

        return array_values(array_map(function (mixed $issue): array {
            if (!is_array($issue)) {
                throw new InvalidArgumentException('issues items must be objects.');
            }

            $type = LearningEvaluationIssueType::tryFrom($this->requiredString($issue, 'type'));

            if (!$type instanceof LearningEvaluationIssueType) {
                throw new InvalidArgumentException('issue type is not supported.');
            }

            $severity = $this->requiredString($issue, 'severity');

            if (!in_array($severity, ['low', 'medium', 'high'], true)) {
                throw new InvalidArgumentException('issue severity is not supported.');
            }

            return [
                'type' => $type->value,
                'severity' => $severity,
                'evidence' => $this->requiredString($issue, 'evidence'),
                'explanation' => $this->requiredString($issue, 'explanation'),
            ];
        }, $issues));
    }

    /**
     * @return array{action:string,reason:string}
     */
    private function nextStep(mixed $nextStep): array
    {
        if (!is_array($nextStep)) {
            throw new InvalidArgumentException('next_step must be an object.');
        }

        $action = LearningEvaluationNextAction::tryFrom($this->requiredString($nextStep, 'action'));

        if (!$action instanceof LearningEvaluationNextAction) {
            throw new InvalidArgumentException('next_step.action is not supported.');
        }

        return [
            'action' => $action->value,
            'reason' => $this->requiredString($nextStep, 'reason'),
        ];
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
