<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\ValueObjects\CoachGenerationReason;

final class CoachGenerationFailureClassifier
{
    public function code(?string $message, ?CoachGenerationReason $reason = null): string
    {
        if (in_array($reason, [
            CoachGenerationReason::PROVIDER_UNAVAILABLE,
            CoachGenerationReason::INVALID_CONTRACT,
            CoachGenerationReason::COACH_RUNTIME_MISSING,
            CoachGenerationReason::COACH_RUNTIME_DISABLED,
        ], true)) {
            return $reason->value;
        }

        $text = $this->normalize((string) $message);

        if (str_contains($text, 'final assessment')) {
            return 'missing_final_assessment';
        }

        if (str_contains($text, 'evidence id') || str_contains($text, 'evidence_ids') || str_contains($text, 'authorized evidence')) {
            return 'missing_evidence_id';
        }

        if (str_contains($text, 'anchored') || str_contains($text, 'source evidence') || str_contains($text, 'authorized source')) {
            return 'activity_not_anchored';
        }

        if (str_contains($text, 'user action') || str_contains($text, 'concrete learner action')) {
            return 'activity_without_action';
        }

        if (str_contains($text, 'generic') || str_contains($text, 'vague')) {
            return 'generic_plan';
        }

        return $reason?->value ?? 'quality_gate';
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower($value);

        return strtr($value, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);
    }
}
